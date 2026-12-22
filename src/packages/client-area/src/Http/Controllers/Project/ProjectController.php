<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Http\Requests\Project\CopyProjectRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectDestroyRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectListRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PanelAlpha\ClientArea\Projects\ProjectListService;
use PanelAlpha\ClientArea\Projects\ProjectService;
use PanelAlpha\ClientArea\Projects\ProjectBackupDetails;
use PanelAlpha\ClientArea\Projects\ProjectSourceDetails;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\EngineClient\Support\StoredBackup;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\ClientAreaRouteCall;
use PanelAlpha\ClientArea\UserApi\KeyProjectLimit;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectCopyTool;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;

/**
 * Client Area project list and detail. Reference implementation of the
 * package pattern: visibility comes from ApplicationRepository, the
 * {application} parameter is already scoped to the user by route binding,
 * and nothing here knows which edition is running – except Copy Project: the
 * single-server Client Area hides that page, and the Community panel refuses
 * its route too ({@see self::COPY_REFUSAL}).
 * List/search/sort/paginate lives in ProjectListService, lifecycle in
 * ProjectService.
 */
final class ProjectController extends Controller
{
    use ResolvesAuthenticatedUser;

    /** The Engine's own text for a project whose delete is running. */
    public const string DELETE_RUNNING = "Project '%s' is being deleted. Wait for it to finish.";

    private const string DELETE_LOCK = 'client-area:project-delete:';

    /** Longer than the Engine's delete takes (34-139 s measured); released at the end, or after this if the request dies. */
    private const int DELETE_LOCK_SECONDS = 300;

    /** A delete the Engine refuses as busy ends well within this; one that goes through takes far longer. */
    private const int DELETE_WAIT_SECONDS = 5;

    public const COPY_REFUSAL = 'Copying a project is not available in Single Server Community.';

    public function __construct(
        private readonly ProjectListService $list,
        private readonly ProjectPresenter $presenter,
        private readonly ProjectService $projects,
        private readonly ProjectSourceDetails $sourceDetails,
        private readonly ProjectWordPressDetails $wordpressDetails,
        private readonly ProjectBackupDetails $backupDetails,
        private readonly CommunityPanel $communityPanel,
    ) {}

    public function index(ProjectListRequest $request): JsonResponse
    {
        $params = $request->validated();
        $key = ApiKeyGate::callOf($request);

        return response()->json($this->list->paginate($this->authenticatedUser($request), [
            'page' => Payload::int($params['page'] ?? null),
            // A key gets the page the API document and `project_list` promise
            // when it names none; the Client Area always sends its own.
            'per_page' => Payload::int($params['per_page'] ?? null) ?? ($key === null ? null : ProjectListService::API_PAGE_SIZE),
            'sort_by' => Payload::nullableString($params['sort_by'] ?? null),
            'sort_dir' => Payload::nullableString($params['sort_dir'] ?? null),
            'search_term' => Payload::nullableString($params['search_term'] ?? null),
            'labels' => Payload::nullableString($params['labels'] ?? null),
            'server_account_id' => Payload::int($params['server_account_id'] ?? null),
            // A tool's `project_list` answers a staging copy as a row of its own.
            'staging_rows' => $request->attributes->get(ClientAreaRouteCall::ATTRIBUTE) === true,
            'only_projects' => $key?->abilities->projects() ?? ClientAreaRouteCall::projectsOf($request),
        ]));
    }

    /**
     * The single project from the mirror: its usage tiles come from the synced
     * project. A deployed (git/files) project adds its Source card –
     * stack, database and last deploy – from the cache a queued refresh fills
     * ({@see ProjectSourceDetails}); no live Engine read, and the list never
     * carries it. A WordPress project adds its core version, available core
     * updates and plugins the same way ({@see ProjectWordPressDetails}).
     */
    public function show(Request $request, Application $application): JsonResponse
    {
        $project = $this->presenter->present($application, $this->authenticatedUser($request));

        $project = $this->sourceDetails->apply($application, $project);
        $project = $this->wordpressDetails->apply($application, $project);

        return response()->json(['data' => $this->backupDetails->apply($application, $project)]);
    }

    /**
     * POST /projects/{application}/copy – copy the project into the service
     * the user picked, or their only service that can take it
     * ({@see ProjectService::copy()}). The copy runs in the background and the
     * CA is told through `user.instance.installation_finished|failed`; the body
     * names the copy (`data.id`, `data.username`) for an API client and, for a
     * copy onto another server, what it does not bring (`meta`). Community
     * refuses the route: its Client Area does not offer the page.
     */
    public function copy(CopyProjectRequest $request, Application $application): JsonResponse
    {
        if ($this->communityPanel->active()) {
            return response()->json(['message' => self::COPY_REFUSAL], 403);
        }
        KeyProjectLimit::assertMayCreateProjects($request, ProjectCopyTool::NAME);

        $result = $this->projects->copy($application, $request->user() ?? abort(401), $request->filled('service_id') ? $request->integer('service_id') : null);
        $copy = $result->application;

        $answer = ['success' => true, 'data' => ['id' => $copy->id, 'username' => $copy->engine_username]];
        if ($result->copiedAcross) {
            // What a copy onto another server does not bring, for an API
            // client; the Client Area's Copy shows no note.
            $answer['meta'] = ['copied_to_other_server' => true, 'not_restored' => StoredBackup::NOT_RESTORED, 'note' => StoredBackupFailure::note([])];
        }

        return response()->json($answer, 202);
    }

    /**
     * DELETE /projects/{application}; 202 when the delete is left to DeleteProjectJob: the Engine is busy, or
     * went away before it answered.
     *
     * One delete of a project at a time, or a second one would read the
     * Engine's 404 as done. Another delete waits a moment, so a first one the
     * Engine refused as busy is answered by the Engine, not as "is being
     * deleted"; one still running, or left to DeleteProjectJob, gets that 409,
     * and a row that is gone 404.
     */
    public function destroy(ProjectDestroyRequest $request, Application $application): JsonResponse
    {
        $lock = Cache::lock(self::DELETE_LOCK.$application->id, self::DELETE_LOCK_SECONDS);
        if (! self::heldWithinWait($lock)) {
            return self::deleteRunning($application);
        }

        try {
            if ($application->fresh() === null) {
                throw (new ModelNotFoundException)->setModel(Application::class, [$application->id]);
            }
            if (PendingProjectDelete::deferred($application->id)) {
                return self::deleteRunning($application);
            }

            // The Engine refuses a delete while an install keeps the project busy,
            // so "Cancel Installation" and "Cancel Migration" wait for it to end.
            $defer = $request->boolean('defer_while_busy') || self::installing($application);
            if (! $this->projects->delete($application, $defer)) {
                return response()->json(['success' => true], 202);
            }

            // A user's own delete tells the admins (old `InstanceDeletedByUser`); a
            // staging's does not, as before. An admin delete uses ProjectService
            // directly and stays silent.
            $this->projects->announceUserDelete($application);
        } catch (EngineUnavailableException $e) {
            if (! $e->cutOff()) {
                throw $e;
            }
            // The Engine went away with the delete half done: finished once it
            // answers, or the project would stay listed as active without its site.
            ProjectService::deleteLater($application);

            return response()->json(['success' => true], 202);
        } finally {
            $lock->release();
        }

        return response()->json(['success' => true]);
    }

    private static function heldWithinWait(Lock $lock): bool
    {
        try {
            $lock->block(self::DELETE_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return false;
        }

        return true;
    }

    private static function deleteRunning(Application $application): JsonResponse
    {
        return response()->json(['message' => sprintf(self::DELETE_RUNNING, (string) $application->engine_username)], 409);
    }

    /**
     * The project is still being set up: a WordPress install (clean or from a
     * template) or import runs, or the Engine still creates the empty project
     * either of them fills.
     */
    private static function installing(Application $application): bool
    {
        return $application->wordpressInstall?->status === WordPressInstall::IN_PROGRESS
            || $application->wordpressImport?->isUnfinished() === true
            || ($application->status === 'pending' && ! $application->isStaging() && ! $application->isContainer());
    }
}
