<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Requests\Project\PushToAppRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\StagingRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Projects\StagingService;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\UserApi\KeyProjectLimit;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectStagingTool;
use Throwable;

/**
 * Staging of one project. The Engine owns the copy; the
 * service orchestrates and the project payload is the same as everywhere.
 *
 * A route that acts on the other side of the pair (a push, its diff, the
 * retry of a staging) also needs that side in the key's project limit
 * ({@see KeyProjectLimit}): the key gate checks only the project the route names.
 * A key limited to some projects makes no staging copy: that is a new project.
 */
final class StagingController extends Controller
{
    use ResolvesAuthenticatedUser;

    private const string PUSH_TO_LIVE = 'user.instance.staging.push_to_live';

    private const string PUSH_TO_STAGING = 'user.instance.staging.push_to_staging';

    public function __construct(
        private readonly StagingService $staging,
        private readonly ProjectPresenter $presenter,
        private readonly ApplicationRepository $applications,
        private readonly AccessResolver $access,
        private readonly RequestActivity $activity,
    ) {}

    public function store(StagingRequest $request, Application $application): JsonResponse
    {
        KeyProjectLimit::assertMayCreateProjects($request, ProjectStagingTool::NAME);
        $staging = $this->staging->create($application, $request->validated());

        $this->logStaging($application, $staging);

        // The old InstanceResource of the just-created staging answered 201.
        return response()->json(['data' => $this->presenter->present($staging, $this->authenticatedUser($request))], 201);
    }

    public function retry(StagingRequest $request, Application $application, string $stagingId): JsonResponse
    {
        KeyProjectLimit::assertReaches($request, $application->stagings->find($stagingId));
        $staging = $this->staging->retry($application, $stagingId, $request->validated());

        $this->logStaging($application, $staging);

        return response()->json(['data' => $this->presenter->present($staging, $this->authenticatedUser($request))]);
    }

    public function pushToLive(PushToAppRequest $request, Application $application): JsonResponse
    {
        $this->assertSeesLiveProject($request, $application);
        KeyProjectLimit::assertReaches($request, $application->stagingOf);
        $this->whileReplacing($application->stagingOf, fn () => $this->staging->pushToLive($application, $request->validated()));
        $this->logPush($request, self::PUSH_TO_LIVE, $application, $application->stagingOf);

        return response()->json(['success' => true]);
    }

    public function pushToStaging(PushToAppRequest $request, Application $application): JsonResponse
    {
        KeyProjectLimit::assertReaches($request, $this->newestStaging($application));
        $this->whileReplacing($this->newestStaging($application), fn () => $this->staging->pushToStaging($application, $request->validated()));
        $this->logPush($request, self::PUSH_TO_STAGING, $application, $this->newestStaging($application));

        return response()->json(['success' => true]);
    }

    /**
     * The staging a push to staging targets: the newest one, as
     * {@see StagingService::pushToStaging()} picks it.
     */
    private function newestStaging(Application $live): ?Application
    {
        $newest = $live->stagings->sortByDesc('id')->first();

        return $newest instanceof Application ? $newest : null;
    }

    /**
     * Marks the push's target as being replaced ({@see ProjectReplaceMark}) so
     * its file manager and WordPress tools refuse writes until the push
     * watcher ends; set before the Engine call (a fast watcher cannot clear it
     * first) and cleared when the push is refused, unless another restore or
     * push set it first: that one's watcher ends it.
     *
     * @param  callable(): void  $push
     */
    private function whileReplacing(?Application $target, callable $push): void
    {
        $owned = $target !== null && ProjectReplaceMark::start($target->id);

        try {
            $push();
        } catch (Throwable $e) {
            if ($target !== null && $owned) {
                ProjectReplaceMark::end($target->id);
            }

            throw $e;
        }
    }

    /**
     * `GET /projects/{application}/push-to-live` – the push dialog's table diff
     * for a staging against its live parent. The old route had no privilege.
     */
    public function pushToLiveShow(Request $request, Application $application): JsonResponse
    {
        $this->assertSeesLiveProject($request, $application);
        KeyProjectLimit::assertReaches($request, $application->stagingOf);

        return response()->json(['data' => $this->staging->pushToLiveDiff($application)]);
    }

    /**
     * A staging copy reaches its live project only for a user who can see
     * that project too: a copy moved to another owner's service must not read
     * or overwrite the original owner's live site (404, as for any project the
     * user cannot see). A share on the live project must also allow the push
     * there: owning a moved copy gives every privilege on the copy alone.
     */
    private function assertSeesLiveProject(Request $request, Application $staging): void
    {
        if ($staging->staging_of_id === null) {
            return;
        }
        $user = $this->authenticatedUser($request);
        $live = $this->applications->findForUser($user, $staging->staging_of_id);
        abort_unless($this->access->allows($user, $live, 'general.push_to_live'), 403, 'You do not have permission to perform this action.');
    }

    /**
     * `GET /projects/{application}/push-to-staging` – the push dialog's table
     * diff for a live project against its staging.
     */
    public function pushToStagingShow(Request $request, Application $application): JsonResponse
    {
        KeyProjectLimit::assertReaches($request, $this->newestStaging($application));

        return response()->json(['data' => $this->staging->pushToStagingDiff($application)]);
    }

    public function preCheck(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->staging->preCheck($application)]);
    }

    /**
     * `staging.create` / `staging.retry_install` render the **second**
     * Application payload entry (`LogItem.vue:99-101` →
     * `InstanceLogMixin::getCreatedStagingInfo`), so the parent goes first and
     * the staging second. MySQL re-sorts JSON object keys, so the activity
     * presenter rebuilds that order from the snapshot ids when it presents the
     * row.
     */
    private function logStaging(Application $parent, Application $staging): void
    {
        RequestActivity::attach([
            RequestActivity::projectKey($parent->id) => $this->stagingSnapshot($parent),
            RequestActivity::projectKey($staging->id) => $this->stagingSnapshot($staging),
        ]);
    }

    /**
     * A push is told in both projects' logs, naming both and what went over:
     * the row of the pushed project is the request's own, and the replaced
     * project, whose files or database it changed, gets one of its own. That one
     * outlives the staging copy.
     */
    private function logPush(PushToAppRequest $request, string $action, Application $source, ?Application $target): void
    {
        if ($target === null) {
            return;
        }
        $params = $request->validated();
        $payload = [
            RequestActivity::projectKey($source->id) => $this->stagingSnapshot($source),
            RequestActivity::projectKey($target->id) => $this->stagingSnapshot($target),
            'overwrite_files' => (bool) ($params['overwrite_files'] ?? false),
            'push_db' => (bool) ($params['push_db'] ?? false),
        ];

        RequestActivity::attach($payload);
        $this->activity->record($request, $action, $this->authenticatedUser($request)->getAuthIdentifier(), $target->id, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function stagingSnapshot(Application $application): array
    {
        return [
            'id' => $application->id,
            'name' => $application->name,
            'domain' => $application->domain,
            'type' => $application->type,
        ];
    }
}
