<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\EngineGitSourceAttacher;
use PanelAlpha\ClientArea\Projects\GitSourceRecord;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use Throwable;

/**
 * Attaches the git source to the container project the onboarding domain step
 * created, once that project's create task has finished. The domain step
 * answers `202` while the Engine still builds the container, and
 * `POST /projects/{u}/source` answers a busy 409 until then, so the attach
 * retries inside this job; a `project_not_eligible` or any other non-transient
 * refusal notifies `installation_failed`.
 *
 * Once the Engine accepts, the task goes to {@see WatchDeployJob}. A
 * `source_already_attached` means another deploy already follows the source,
 * so this attach ends without a failure or notification.
 */
final class AttachGitSourceJob implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    /** Hard wall-clock cap from the first attempt. */
    public const WALL_CLOCK_SECONDS = 1800;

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
    }

    public function handle(): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        try {
            $taskId = (new ProjectsApi($application->engine()))->attachSource($application->engineProject(), $this->source);
        } catch (EngineUnavailableException) {
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            // The source is already attached: this attach duplicates the
            // deploy the CA is already following, so it ends without a failure
            // or notification.
            if ($e->engineStatus === 409 && $e->hasProblem('source_already_attached')) {
                return;
            }

            if (EngineGitSourceAttacher::isBusy($e)) {
                // The create task is still preparing the container: wait.
                $this->retryLater($application, $startedAt, 0);

                return;
            }

            if ($e->engineStatus >= 500) {
                $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);

                return;
            }

            $this->fail($application, EngineErrors::message($e));

            return;
        } catch (EngineValidationException $e) {
            $this->fail($application, EngineErrors::message($e));

            return;
        }

        GitSourceRecord::store($application, $this->source['git_repo'], $this->source['git_token']);

        WatchDeployJob::dispatch(
            $application->id,
            $taskId,
            $this->finishedType,
            $this->failedType,
            sourceType: DeployState::SOURCE_GIT,
        );
    }

    /**
     * Safety net: an unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        ClientAreaNotificationRequested::dispatch($application, $this->failedType, message: 'The git source attach stopped.', isError: true);
    }

    /**
     * Re-dispatch the next attempt: a busy project polls after
     * {@see self::POLL_SECONDS}, an Engine hiccup backs off. The wall-clock cap
     * ends the attach so the CA spinner never hangs.
     */
    private function retryLater(Application $application, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->fail($application, 'The project did not become ready for its git source in time.');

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

    private function fail(Application $application, string $message): void
    {
        ClientAreaNotificationRequested::dispatch($application, $this->failedType, message: $message, isError: true);
    }
}
