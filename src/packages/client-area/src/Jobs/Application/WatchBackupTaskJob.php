<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Listeners\SearchReplaceOnDomainChange;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Projects\WordPressSiteName;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use Throwable;

/**
 * Follows one backup `202 + task` (`POST /backups`, `…/restore`, `DELETE`) to
 * its end and notifies the CA with the finished row, so the backups table and
 * its status spinner settle. A delete has no row left, so the pre-delete
 * snapshot is sent with the terminal status.
 *
 * Carries ids and plain arrays, not models: the project may be deleted while
 * the task runs. One poll per dispatch, re-dispatched to the 1 h cap, an
 * Engine hiccup only delaying the next poll.
 */
final class WatchBackupTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    /** Hard wall-clock cap from the first poll. */
    public const WALL_CLOCK_SECONDS = 3600;

    private const POLL_SECONDS = 3;

    private const TERMINAL = ['completed', 'failed', 'cancelled'];

    /**
     * A restore's: the host the WordPress site answered on when the restore
     * started (its `home`), null when it restores no database or was not read.
     * Not promoted, so an already queued job reads null.
     */
    public ?string $siteHost = null;

    /**
     * A restore's: whether it puts back the backup's files, wp-config.php
     * included. Not promoted, so an already queued job reads false.
     */
    public bool $restoresFiles = false;

    /**
     * A restore's: whether the project was named after the site's title that
     * the restored database replaces ({@see WordPressSiteName}). Not promoted,
     * so an already queued job reads false.
     */
    public bool $siteNamed = false;

    /**
     * @param  string  $action  create|restore|delete (the old CA type segment)
     * @param  array<string, mixed>  $snapshot  the 202 row, sent when a terminal read is impossible
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly int $taskId,
        public readonly int $backupId,
        public readonly string $action,
        public readonly string $finishedType,
        public readonly string $failedType,
        public readonly array $snapshot = [],
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        ?string $siteHost = null,
        bool $restoresFiles = false,
        bool $siteNamed = false,
    ) {
        $this->siteHost = $siteHost;
        $this->restoresFiles = $restoresFiles;
        $this->siteNamed = $siteNamed;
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
            $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($application, $startedAt, $this->hiccupAttempt + 1);

                return;
            }

            $this->finish($application, true, EngineErrors::message($e));

            return;
        }

        $status = Payload::string($task['status'] ?? '');
        if (! in_array($status, self::TERMINAL, true)) {
            $this->retryLater($application, $startedAt, 0);

            return;
        }

        if ($status === 'cancelled' && self::endedByProjectDelete($application)) {
            $this->endReplace();

            return;
        }

        $details = Payload::object($task['details'] ?? null);
        $completed = $status === 'completed';
        $message = $completed ? null : EngineTaskError::ofDetails($details);

        if ($this->action === 'restore') {
            $this->afterRestore($application, $completed);
        }

        RefreshProjectBackupsJob::dispatch($application->id)->onConnection('database');

        $this->finish($application, ! $completed, $message);
    }

    /**
     * The project's delete cancels its backup tasks: that is no failure to tell
     * the user who deleted it.
     */
    private static function endedByProjectDelete(Application $application): bool
    {
        return PendingProjectDelete::pending($application->id);
    }

    /**
     * What the panel keeps about the project that a restore has just replaced.
     */
    private function afterRestore(Application $application, bool $completed): void
    {
        if ($completed) {
            app(WordPressSiteName::class)->replaced($application, $this->siteNamed);
            if ($this->siteHost !== null) {
                $this->keepSiteHost($application, $this->siteHost);
            }
            if ($this->restoresFiles) {
                $application->keepRestoredDebugConstants();
            }
        }

        if ($application->type === Application::TYPE_WORDPRESS) {
            $this->refreshWordPressDetails($application);
        }
    }

    /**
     * The restore put back the backup's WordPress core and plugins, so the
     * cached versions are re-read before the CA hears the restore ended.
     * Best effort.
     */
    private function refreshWordPressDetails(Application $application): void
    {
        app(ProjectWordPressDetails::class)->refresh($application);
    }

    /**
     * A backup taken before a Change Domain brings back the old domain in
     * `home`, `siteurl` and every link. The addresses are moved to the host the
     * site answered on when the restore started, with the search-replace
     * Change Domain runs.
     */
    private function keepSiteHost(Application $application, string $host): void
    {
        $restored = BackupService::siteHost($application);
        if ($restored === null || $restored === $host) {
            return;
        }

        app(SearchReplaceOnDomainChange::class)->searchReplace($application, $restored, $host);
    }

    /**
     * Safety net: any unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $this->endReplace();

        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        // The row was still running; report the watcher failure rather than
        // re-reading a state the Engine may have moved on from.
        ClientAreaNotificationRequested::dispatch(
            $application,
            $this->failedType,
            message: 'The backup watcher stopped.',
            extra: ['backup' => $this->snapshot],
            isError: true,
            includeInstance: false,
        );
    }

    private function finish(Application $application, bool $isError, ?string $message): void
    {
        $this->endReplace();

        $backup = $this->snapshot;

        // A delete leaves no backup to read; a create/restore's terminal row is
        // the Engine's (the API marks the status `completed`/`failed`).
        if ($this->action !== 'delete') {
            try {
                $fresh = (new BackupsApi($application->engine()))->show($application->engineProject(), $this->backupId);
                $backup = app(BackupService::class)->present($fresh);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $payload = ['backup' => $backup];
        if ($isError && is_string($message) && $message !== '') {
            $payload['message'] = $message;
        }

        ClientAreaNotificationRequested::dispatch(
            $application,
            $isError ? $this->failedType : $this->finishedType,
            extra: $payload,
            isError: $isError,
            includeInstance: false,
        );
    }

    /**
     * A restore no longer replaces the project once this watcher stops
     * following it ({@see ProjectReplaceMark}).
     */
    private function endReplace(): void
    {
        if ($this->action === 'restore') {
            ProjectReplaceMark::end($this->applicationId);
        }
    }

    private function retryLater(Application $application, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->finish($application, true, 'The backup did not finish in time.');

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch(
            $this->applicationId,
            $this->taskId,
            $this->backupId,
            $this->action,
            $this->finishedType,
            $this->failedType,
            $this->snapshot,
            $startedAt,
            $hiccupAttempt,
            $this->siteHost,
            $this->restoresFiles,
            $this->siteNamed,
        )->delay(now()->addSeconds($delay));
    }
}
