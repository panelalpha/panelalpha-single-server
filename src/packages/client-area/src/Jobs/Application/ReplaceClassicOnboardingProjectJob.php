<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\GitSourceRecord;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Provisioning\ProvisionResult;
use Throwable;

/**
 * Replaces the untouched classic project the CA's plain domain step created
 * with a container project that carries the repository, then follows the
 * create task.
 *
 * The domain step creates a classic project, and the Engine refuses
 * `POST /projects/{u}/source` on it. So the empty classic project is deleted
 * and the container project is created with the same domain and username, on
 * the row's own Engine and in the row's own service
 * (`ProvisionRequest::$replaces`), so `ApplicationProvisioner::provision()`
 * finds the panel row the CA already holds instead of orphaning it. The
 * create task is handed to {@see WatchDeployJob}; the panel keeps no deploy row.
 */
final class ReplaceClassicOnboardingProjectJob implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * One attempt makes two Engine calls, the delete and the create, each
     * allowed `engine_timeout`; set in the constructor to
     * {@see OnboardingDeployService::deployLockSeconds()}, so a busy Engine
     * cannot get the job killed between the delete and the create.
     */
    public int $timeout = 60;

    /**
     * The fast worker's own `--timeout`, below the `database` connection's
     * `retry_after` (150), so a long `engine_timeout` cannot let a second
     * worker take the job while the first still runs it.
     */
    public const MAX_TIMEOUT_SECONDS = 120;

    public const QUEUE = 'engine-tasks';

    /** Hard wall-clock cap from the first attempt. */
    public const WALL_CLOCK_SECONDS = 1800;

    /**
     * How long a `replacing_at` marker keeps the row across a sync after the
     * job is lost: the wall-clock cap plus the longest backoff a survivor could
     * still be sleeping (mirrors `WatchStagingJob::STALE_AFTER_SECONDS`).
     */
    public const STALE_AFTER_SECONDS = self::WALL_CLOCK_SECONDS + EnginePoll::BACKOFF_MAX_SECONDS;

    private const POLL_SECONDS = 3;

    /**
     * @param  array{git_repo: string, git_branch: string|null, git_token: string|null, env_vars: array<string, string|null>}  $source
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly array $source,
        public readonly string $finishedType,
        public readonly string $failedType,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
    ) {
        $this->onQueue(self::QUEUE);
        $this->timeout = min(OnboardingDeployService::deployLockSeconds(), self::MAX_TIMEOUT_SECONDS);
    }

    public function handle(
        ApplicationProvisioner $provisioner,
        AccessResolver $access,
    ): void {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        $this->holdTheRow($application);

        if (! $this->deleteClassic($application, $startedAt)) {
            return;
        }

        if (! self::stillExists($application)) {
            return;
        }

        $owner = $access->usersFor($application)->first();
        if (! $owner instanceof Authenticatable) {
            $this->fail($application, 'The project could not be replaced.');

            return;
        }

        $result = $this->createContainer($provisioner, $owner, $application, $startedAt);
        if ($result === null) {
            return;
        }

        $this->adoptReplacement($application, $result);
    }

    /**
     * Keeps the row across the Engine gap: the delete removes the only Engine
     * project with this username, so a concurrent sync would delete the row
     * the CA holds before the create lands on it. The row stays `pending`
     * across the swap.
     */
    private function holdTheRow(Application $application): void
    {
        $application->forceFill(['replacing_at' => now(), 'status' => 'pending'])->save();
    }

    /**
     * Whether the project was not deleted while the classic one was: the
     * create would bring it back.
     */
    private static function stillExists(Application $application): bool
    {
        return Application::query()->whereKey($application->id)->exists();
    }

    /**
     * Deletes the empty classic project; false when this attempt ends here
     * (retried or failed). A 404 means an earlier attempt already deleted it
     * (the delete ran, but its answer was lost), so the create goes on. A 409
     * means the domain-step create task is still preparing the account: poll,
     * and do not count it as a hiccup.
     */
    private function deleteClassic(Application $application, int $startedAt): bool
    {
        try {
            (new ProjectsApi($application->engine()))->delete($application->engineProject());
        } catch (EngineRequestException $e) {
            return $this->afterRefusedDelete($application, $startedAt, $e);
        } catch (EngineUnavailableException) {
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);

            return false;
        } catch (EngineValidationException $e) {
            $this->fail($application, EngineErrors::message($e));

            return false;
        }

        return true;
    }

    private function afterRefusedDelete(Application $application, int $startedAt, EngineRequestException $e): bool
    {
        if ($e->engineStatus === 404) {
            return true;
        }

        if ($e->engineStatus === 409) {
            $this->retryLater($application, $startedAt, 0);
        } elseif ($e->engineStatus >= 500) {
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);
        } else {
            $this->fail($application, EngineErrors::message($e));
        }

        return false;
    }

    /**
     * Creates the container project with the same domain and username; null
     * when this attempt ends here. The provisioner's own refusal (a suspended
     * service, a service gone) ends the swap with its message; a transient
     * Engine failure is retried with backoff until the wall-clock cap.
     */
    private function createContainer(
        ApplicationProvisioner $provisioner,
        Authenticatable $owner,
        Application $application,
        int $startedAt,
    ): ?ProvisionResult {
        try {
            return $provisioner->provision($owner, $this->containerRequest($application));
        } catch (ValidationException $e) {
            $message = Payload::nullableString(Arr::first(Arr::flatten($e->errors())));
            $this->restoreClassic($provisioner, $owner, $application);
            $this->fail($application, $message !== null && $message !== '' ? $message : 'The project could not be replaced.');
        } catch (EngineValidationException $e) {
            $this->restoreClassic($provisioner, $owner, $application);
            $this->fail($application, EngineErrors::message($e));
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);
            } else {
                $this->restoreClassic($provisioner, $owner, $application);
                $this->fail($application, EngineErrors::message($e));
            }
        } catch (EngineUnavailableException) {
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);
        }

        return null;
    }

    private function containerRequest(Application $application): ProvisionRequest
    {
        return new ProvisionRequest(
            domain: $application->domain,
            username: $application->engine_username,
            gitRepo: $this->source['git_repo'],
            gitBranch: $this->source['git_branch'],
            gitToken: $this->source['git_token'],
            template: 'dind',
            envVars: $this->source['env_vars'],
            replaces: $application,
        );
    }

    /**
     * The row is no longer a fresh classic onboarding project, and its task is
     * what the watcher follows. Clearing the marker lets the sync reconcile the
     * row again. The replacement has no backup schedule, so the default-schedule
     * decision is reopened. Until the next sync the row reads as one the panel
     * just created (`pending`, nothing mirrored), so a redeploy or a cancel is
     * not refused as "classic".
     */
    private function adoptReplacement(Application $application, ProvisionResult $result): void
    {
        self::keepTheRow($application, $result->application);

        $application->forceFill([
            'status' => 'pending',
            'engine_payload' => null,
            'onboarding_at' => null,
            'replacing_at' => null,
            'auto_backup_state' => null,
            'auto_backup_attempted_at' => null,
        ])->save();

        GitSourceRecord::store($application, $this->source['git_repo'], $this->source['git_token']);

        WatchDeployJob::dispatch(
            $application->id,
            $result->taskId,
            $this->finishedType,
            $this->failedType,
            sourceType: DeployState::SOURCE_GIT,
        );
    }

    /**
     * Safety net: an unexpected exception must still end the CA spinner.
     *
     * The job can die mid-swap, with the classic project deleted and the
     * container project still landing. Releasing the marker then would let a
     * sync delete the row while the Engine lists no project, and the finished
     * project would come back as a row of no service. So the marker is
     * released only while the Engine has a project of the row's username;
     * otherwise it keeps the row until it goes stale.
     */
    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        if (self::engineHasProject($application)) {
            $application->forceFill(['replacing_at' => null])->save();
        }

        ClientAreaNotificationRequested::dispatch($application, $this->failedType, message: 'The project could not be replaced.', isError: true);
    }

    /**
     * Whether the row's Engine answers its project. Not found, a refusal or no
     * answer all count as no.
     */
    private static function engineHasProject(Application $application): bool
    {
        try {
            (new ProjectsApi($application->engine()))->show($application->engineProject());
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Re-dispatch the next attempt: a busy delete polls after
     * {@see self::POLL_SECONDS}, an Engine hiccup backs off. The wall-clock cap
     * ends the replacement so the CA spinner never hangs.
     */
    private function retryLater(Application $application, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->fail($application, 'The project could not be replaced in time.');

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch(
            $this->applicationId,
            $this->source,
            $this->finishedType,
            $this->failedType,
            $startedAt,
            $hiccupAttempt,
        )->delay(now()->addSeconds($delay));
    }

    /**
     * When the Engine ignored the requested username, the provisioner mirrors a
     * second row. Keep the row the CA already holds: move the new Engine binding
     * onto it and drop the stray row.
     */
    private static function keepTheRow(Application $application, Application $new): void
    {
        if ($new->id === $application->id) {
            return;
        }

        $binding = [
            'engine_id' => $new->engine_id,
            'engine_username' => $new->engine_username,
            'engine_project_id' => $new->engine_project_id,
            'engine_payload' => $new->engine_payload,
            'domain' => $new->domain,
            'status' => $new->status,
        ];
        $new->delete();
        $application->forceFill($binding)->save();
    }

    /**
     * The create was refused after the empty classic project was deleted, which
     * would leave the row `pending` with no project behind it. The classic
     * project is put back with the same domain and username, so the client can
     * correct the deploy and send it again. If the Engine refuses the classic
     * project too, the row stays as it was and the failure is still reported.
     * Nothing of the deleted project is mirrored any more (the sync describes
     * the new one); the onboarding marker stays.
     */
    private function restoreClassic(ApplicationProvisioner $provisioner, Authenticatable $owner, Application $application): void
    {
        try {
            $result = $provisioner->provision($owner, new ProvisionRequest(
                domain: $application->domain,
                username: $application->engine_username,
                replaces: $application,
            ));
        } catch (Throwable $e) {
            report($e);

            return;
        }

        self::keepTheRow($application, $result->application);
        $application->forceFill(['status' => 'pending', 'engine_payload' => null])->save();
    }

    /**
     * The swap is over: the sync reconciles the row again.
     */
    private function fail(Application $application, string $message): void
    {
        $application->forceFill(['replacing_at' => null])->save();

        ClientAreaNotificationRequested::dispatch($application, $this->failedType, message: $message, isError: true);
    }
}
