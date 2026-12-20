<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\CrossServerRestore;
use PanelAlpha\ClientArea\Projects\MirrorRow;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * Follows a project made from a backup (the Engine's restore-into). The
 * Engine created the project at the 202 and records the restore on it:
 * `details.async_status.restore` goes `pending` → `completed` or `failed`,
 * with the reason in `details.error`. This job reads the project until the
 * restore ends, mirrors it and tells the Client Area with the new project:
 * `user.instance.installation_finished` or `user.instance.installation_failed`.
 *
 * A failed restore leaves the project on the Engine with its error, ready to
 * delete; its row stays and shows it. A project the Engine no longer has is a
 * failure and its row goes.
 *
 * A project made from a backup another server took (`$stored`) is followed
 * the same way. When its restore fails, the task `$taskId` says why by a
 * stable code, which the panel words itself. When it ends well, the panel
 * sets again what it can of what such a restore does not bring back and the
 * notification says what was left out ({@see CrossServerRestore::settle()}).
 *
 * A transport failure or a 5xx re-dispatches with backoff until the
 * wall-clock cap; `failed()` always ends the CA spinner.
 */
final class WatchRestoreIntoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    public const FINISHED_TYPE = 'user.instance.installation_finished';

    public const FAILED_TYPE = 'user.instance.installation_failed';

    public const GENERIC_FAILURE = 'The project could not be created from the backup.';

    /** Hard wall-clock cap. */
    public const WALL_CLOCK_SECONDS = 3600;

    private const POLL_SECONDS = 3;

    /**
     * @param  int|null  $taskId  the Engine task of a restore from a store
     * @param  array{container: int, project: string, backup: int, moved?: bool}|null  $stored  the backup in the store, for a restore onto another server (`moved`: its project is gone)
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        public readonly ?int $taskId = null,
        public readonly ?array $stored = null,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        $project = $this->readProject($application, $startedAt);
        if ($project === null) {
            return;
        }

        $details = Payload::object($project['details'] ?? null);
        $restore = $this->restoreStatus($application, $details);
        if ($restore !== 'completed' && $restore !== 'failed') {
            $this->retryLater($application, $startedAt, 0);

            return;
        }

        $mirrored = $synchronizer->mirror($application->engine_id, $project) ?? $application;

        if ($restore === 'completed') {
            $this->announceRestored($mirrored);

            return;
        }

        $this->notifyFailed($mirrored, $this->failureOf($mirrored, $details));
    }

    /**
     * The project's Engine answer; null when this attempt ends here (retried
     * or failed). A 404 means the project is gone, so its row goes too.
     *
     * @return array<string, mixed>|null
     */
    private function readProject(Application $application, int $startedAt): ?array
    {
        try {
            return (new ProjectsApi($application->engine()))->show($application->engineProject());
        } catch (EngineUnavailableException) {
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);
            } elseif ($e->engineStatus === 404) {
                $this->notifyFailed($application, self::GENERIC_FAILURE);
                MirrorRow::forget($application);
            } else {
                $this->notifyFailed($application, EngineErrors::message($e));
            }
        } catch (EngineValidationException|EngineException $e) {
            $this->notifyFailed($application, EngineErrors::message($e));
        }

        return null;
    }

    /**
     * The restore's `async_status.restore`. A restore from a store is also
     * over when its task says so, should the project not carry the restore's
     * status.
     *
     * @param  array<string, mixed>  $details
     */
    private function restoreStatus(Application $application, array $details): ?string
    {
        $restore = Payload::nullableString(Payload::object($details['async_status'] ?? null)['restore'] ?? null);

        return $restore === 'completed' || $restore === 'failed' ? $restore : $this->taskStatus($application);
    }

    private function announceRestored(Application $mirrored): void
    {
        $extra = [];
        if ($this->stored !== null) {
            $settled = app(CrossServerRestore::class)->settle($mirrored, $this->stored);
            $extra = ['restore_note' => $settled['note'], 'not_restored' => $settled['not_restored']];
        }
        ClientAreaNotificationRequested::dispatch($mirrored, self::FINISHED_TYPE, extra: $extra, includeInstance: true);
    }

    /**
     * The task's failure, else the project's error. Its error can name the
     * account's home paths, which the CA must not see.
     *
     * @param  array<string, mixed>  $details
     */
    private function failureOf(Application $mirrored, array $details): string
    {
        $error = Payload::nullableString($details['error'] ?? null);

        return $this->taskFailure($mirrored)
            ?? ($error !== null && $error !== '' ? EngineText::sanitize($error) : self::GENERIC_FAILURE);
    }

    /** `completed` or `failed` once the task of a restore from a store ended; null without one, while it runs or when it cannot be read. */
    private function taskStatus(Application $application): ?string
    {
        if ($this->taskId === null) {
            return null;
        }

        try {
            $status = Payload::nullableString($application->engine()->task($this->taskId)['status'] ?? null);
        } catch (EngineException|EngineValidationException) {
            return null;
        }

        return match ($status) {
            'completed' => 'completed',
            'failed', 'cancelled' => 'failed',
            default => null,
        };
    }

    /**
     * Why the restore from a store failed, by the task's stable code; null
     * without a task, when it cannot be read (the Engine prunes ended tasks)
     * or when it names no failure, so the project's own error is told.
     */
    private function taskFailure(Application $application): ?string
    {
        if ($this->taskId === null) {
            return null;
        }

        try {
            return StoredBackupFailure::task($application->engine()->task($this->taskId));
        } catch (EngineException|EngineValidationException) {
            return null;
        }
    }

    /**
     * Safety net: any unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application !== null) {
            $this->notifyFailed($application, self::GENERIC_FAILURE);
        }
    }

    private function notifyFailed(Application $application, string $message): void
    {
        ClientAreaNotificationRequested::dispatch($application, self::FAILED_TYPE, message: $message, isError: true);
    }

    private function retryLater(Application $application, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->notifyFailed($application, 'The project was not created from the backup in time.');

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch($this->applicationId, $startedAt, $hiccupAttempt, $this->taskId, $this->stored)
            ->delay(now()->addSeconds($delay));
    }
}
