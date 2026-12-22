<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ClassicOnboardingState;
use PanelAlpha\ClientArea\Provisioning\ProvisionWaiter;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Follows the Engine create task of the classic project a plain domain step
 * made. The Engine rolls a failed create back and the next sync drops the
 * row, so a client who has started nothing on the project would never hear
 * why it went: the failure is told as `installation_failed` with the
 * Engine's reason. An install, a template, an import or a git replacement
 * started on the project reports its own end, and a cancelled create is no
 * failure. A task that is gone proves nothing about the project: the sync
 * judges the row.
 */
final class FollowDomainCreateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** Never inline in the domain step's own request, which a sync queue would hold until the create ends. */
    public const string CONNECTION = 'database';

    public const string QUEUE = 'engine-tasks';

    public const string FAILED_TYPE = 'user.instance.installation_failed';

    public const int WALL_CLOCK_SECONDS = 3600;

    public const int POLL_SECONDS = 3;

    public function __construct(
        public readonly int $applicationId,
        public readonly int $taskId,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
    ) {
        $this->onConnection(self::CONNECTION);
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
            $task = $application->engine()->task($this->taskId);
        } catch (EngineUnavailableException) {
            $this->retryLater($startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($startedAt, $this->hiccupAttempt + 1);
            }

            return;
        } catch (EngineException|EngineValidationException) {
            return;
        }

        $status = Payload::string($task['status'] ?? '');
        if (! in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            $this->retryLater($startedAt, 0);

            return;
        }
        if ($status !== 'failed' || ! self::nothingElseStarted($application)) {
            return;
        }

        $reason = EngineTaskError::ofDetails(Payload::object($task['details'] ?? null));
        ClientAreaNotificationRequested::dispatch(
            $application,
            self::FAILED_TYPE,
            message: $reason ?? ProvisionWaiter::CREATE_FAILED,
            isError: true,
        );
    }

    private static function nothingElseStarted(Application $application): bool
    {
        return $application->wordpressInstall === null
            && $application->wordpressImport === null
            && ClassicOnboardingState::isUntouchedOnboardingProject($application)
            && ! ClassicOnboardingState::isReplacing($application);
    }

    private function retryLater(int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            return;
        }

        self::dispatch($this->applicationId, $this->taskId, $startedAt, $hiccupAttempt)
            ->delay(now()->addSeconds(EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS)));
    }
}
