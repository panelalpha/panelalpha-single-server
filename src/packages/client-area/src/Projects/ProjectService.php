<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Events\ProjectDeletedByUser;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Jobs\Application\CopyAcrossServersJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchCopyJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Provisioning\ProvisionResult;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Application lifecycle operations that touch the Engine.
 *
 * Deleting a project is the one place that needs to know both the Engine's
 * refusal semantics and the panel mirror: the Engine answers 409 while a task
 * runs ('busy'), and a 404 means the project is already gone, so the panel
 * mirror is cleaned up either way.
 */
final class ProjectService
{
    public function __construct(
        private readonly GitService $git,
        private readonly WordPressImportService $imports,
        private readonly KeptBackups $keptBackups,
    ) {}

    /**
     * Copy a project into one of the user's own services (the owner, or a
     * sharer holding `general.copy_instance`). A copy is a new project of the
     * service, made as any is ({@see ApplicationProvisioner}), within its
     * project limit. Without `$serviceId` the edition takes the user's only
     * service that can take the copy.
     *
     * An Engine copies only within itself, so a copy onto another server is a
     * restore from a fresh backup in a remote store ({@see CopyAcrossServersJob});
     * where that is not possible the provisioner refuses it.
     *
     * The copy keeps the domain when the target server does not have it yet,
     * else it is named `copied-NNNN-<domain>`
     * ({@see \PanelAlpha\ClientArea\Provisioning\CopyDomain}).
     * {@see WatchCopyJob} follows the Engine's task.
     *
     * @return ProvisionResult the copy, as the panel records it while the Engine makes it
     *
     * @throws ValidationException the provisioner's refusal (the service, its room, another Engine)
     */
    public function copy(Application $source, Authenticatable $user, ?int $serviceId): ProvisionResult
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        // A source whose Engine create or panel install still runs would be
        // copied half-made (the placeholder page, no database) and the copy
        // reported installed; refuse it as Create Staging does.
        if ($source->status === 'pending') {
            throw ValidationException::withMessages([EngineText::STILL_PREPARING]);
        }
        if (app(DeployState::class)->panelInstallRunning($source)) {
            throw ValidationException::withMessages([DeployState::INSTALLATION_IN_PROGRESS]);
        }

        $result = app(ApplicationProvisioner::class)->provision($user, new ProvisionRequest(serviceId: $serviceId, copyOf: $source));
        self::followCopy($source, $result);

        return $result;
    }

    /**
     * Follow a copy the provisioner started: its Engine task within a server
     * ({@see WatchCopyJob}), or, for a copy onto another server, the backup
     * and the fill of the empty project the provisioner made there
     * ({@see CopyAcrossServersJob}).
     *
     * @param  string|null  $purpose  null: the Client Area's Copy; `WatchCopyJob::PURPOSE_*` otherwise
     */
    public static function followCopy(Application $source, ProvisionResult $result, ?string $purpose = null): void
    {
        if ($result->copiedAcross) {
            CopyAcrossServersJob::dispatch($source->id, $result->application->id, CopyAcrossServersJob::STAGE_BACKUP, null, null, now()->getTimestamp(), 0, $purpose);

            return;
        }
        if ($result->taskId !== null) {
            WatchCopyJob::dispatch($source->id, (string) $result->application->engine_username, $result->taskId, now()->getTimestamp(), 0, $purpose);
        }
    }

    /** Tells the admins about a user's own delete; a staging's and an admin's send nothing. */
    public function announceUserDelete(Application $application): void
    {
        if ($application->staging_of_id === null) {
            ProjectDeletedByUser::dispatch($application);
        }
    }

    /**
     * Delete an application on the Engine and drop the local mirror.
     *
     * `$service` is the project's service when the directory no longer finds
     * it (an archived one): its plan decides whether the backups are kept
     * ({@see KeptBackups::keeperOf()}). A deferred delete
     * ({@see DeleteProjectJob}) does not carry it, so it is for a delete that
     * is not deferred.
     *
     * @return bool false when $deferWhileBusy left a busy Engine's delete to DeleteProjectJob
     *
     * @throws EngineRequestException 409 when the Engine is busy and the delete is not deferred
     */
    public function delete(Application $application, bool $deferWhileBusy = false, ?HostingService $service = null): bool
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        // The Engine refuses to delete a live project that has a staging with a
        // 500; check locally and answer the old 422.
        if ($application->stagings()->exists()) {
            // Old text `cannot_remove_with_existing_staging` (messages.php:167).
            throw ValidationException::withMessages([
                'Cannot remove instance with existing staging instance.',
            ]);
        }

        // The git onboarding swaps the Engine project behind the row: between
        // the job's delete of the classic project and its create, an Engine
        // delete answers 404 and the row would go, and the job's create then
        // brings the project back under a new row.
        if (ClassicOnboardingState::isReplacing($application)) {
            throw ValidationException::withMessages([EngineText::STILL_PREPARING]);
        }

        // A staging whose creation the Engine confirmed failed is only removed
        // locally when a `show` answers 404: the Engine marks the failure
        // before it destroys the destination (`Jobs/CreateStaging.php:99-100`).
        // A still **creating** staging takes the normal Engine delete; its
        // 409 while the copy runs bubbles.
        if ($application->staging_create_failed_at !== null) {
            try {
                (new ProjectsApi($application->engine()))->show($application->engineProject());
            } catch (EngineRequestException $e) {
                // Only a `show` 404 proves the destination is already gone, so
                // the row can be dropped without an Engine teardown. Any other
                // answer (403/409/5xx) does not prove it: fall through to the
                // Engine DELETE, the authoritative teardown.
                if ($e->engineStatus === 404) {
                    MirrorRow::forget($application);

                    return true;
                }
            }
        }

        // An import into the project is cancelled (or its ended record
        // dropped) first, so the Engine stops filling a project that goes.
        $this->imports->forget($application);

        // The provider webhook is the panel's to remove; the Engine project
        // delete takes the Engine hook with it. Persist-after-accept: only remove
        // the third-party hook after the Engine accepted.
        // A project whose plan keeps a deleted project's backups keeps its
        // completed backups, for an administrator to restore, where the
        // Engine can keep them.
        $keeper = $this->keptBackups->keeperOf($application, $service);
        $kept = [];
        // An install still running on the project fails while the Engine
        // tears it down ("Project not found"), before this call answers: that
        // failure is no news to the user who deletes the project, so it is
        // held back as for a deferred delete. A delete that does not go
        // through lifts the mark it set, because the project stays.
        $marked = ! PendingProjectDelete::pending($application->id);
        if ($marked) {
            PendingProjectDelete::mark($application->id);
        }
        try {
            // The Engine tears the project down synchronously; the CA consumes
            // the result in this response, so the call stays here but must not
            // be cut off by the default 30 s client timeout.
            $projects = new ProjectsApi($application->engine()->withTimeout(EngineClient::LONG_TIMEOUT_SECONDS));
            $kept = self::deleteOnEngine($projects, $application, $keeper !== null);
        } catch (EngineRequestException $e) {
            // The Engine may keep refusing the delete as busy for a project it no
            // longer has (every other call answers 404); the row still goes.
            $busy = $e->engineStatus === 409 && ! ProjectsApi::refusedByReadOnlyStore($e);
            $gone = $e->engineStatus === 404 || ($busy && self::goneOnEngine($application));

            // A busy project is deleted once it is idle. A project whose
            // backups sit in a store the Engine only reads is refused for
            // good: waiting changes nothing, so the refusal is the answer.
            if (! $gone && $busy && $deferWhileBusy) {
                PendingProjectDelete::mark($application->id);
                DeleteProjectJob::dispatch($application->id);

                return false;
            }

            // Already gone on the Engine: treat as deleted so the CA stops
            // showing it (the old panel did the same for a 404).
            if (! $gone) {
                if ($marked) {
                    PendingProjectDelete::forget($application->id);
                }
                throw $e;
            }
        } catch (Throwable $e) {
            if ($marked) {
                PendingProjectDelete::forget($application->id);
            }
            throw $e;
        }

        if ($keeper !== null) {
            $this->keptBackups->record($application, $keeper, $kept);
        }

        $this->git->deleteProviderWebhook($application);
        MirrorRow::forget($application);
        // Its main domain went with it on the Engine (the paid edition removes
        // that domain's DNS as the plan says).
        $domain = (string) $application->domain;
        if ($domain !== '') {
            ProjectDomainDeleted::dispatch($application, $domain, ProjectDomainCreated::MAIN);
        }

        return true;
    }

    /**
     * Only the Engine's 404 on the project proves it is gone; any other
     * answer, or none, keeps the refusal.
     */
    private static function goneOnEngine(Application $application): bool
    {
        try {
            (new ProjectsApi($application->engine()))->show($application->engineProject());
        } catch (EngineRequestException $e) {
            return $e->engineStatus === 404;
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /**
     * The Engine delete, with `keep_backups` when asked. An Engine token that
     * may not keep backups (a project-scoped one: 403) deletes them with the
     * project rather than keep the project.
     *
     * Engine: core/app/Http/Controllers/UserController.php:1364-1371 (destroy, `kept_backup_ids`)
     *
     * @return list<int> the ids of the backups the Engine kept
     */
    private static function deleteOnEngine(ProjectsApi $projects, Application $application, bool $keepBackups): array
    {
        if (! $keepBackups) {
            $projects->delete($application->engineProject());

            return [];
        }

        try {
            $response = $projects->delete($application->engineProject(), true);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 403) {
                throw $e;
            }
            Log::warning('The Engine refused to keep a deleted project\'s backups; they are deleted with it.', [
                'application' => $application->id,
                'error' => $e->getMessage(),
            ]);
            $projects->delete($application->engineProject());

            return [];
        }

        return Payload::ints($response->json('kept_backup_ids'));
    }
}
