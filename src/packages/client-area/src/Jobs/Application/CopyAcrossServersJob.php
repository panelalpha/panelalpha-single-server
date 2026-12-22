<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\ProjectCopyEnded;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\CrossServerRestore;
use PanelAlpha\ClientArea\Projects\MirrorRow;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Provisioning\BackupSource;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use Throwable;

/**
 * A copy of a project onto another server. An Engine copies only within
 * itself, so across servers a copy is a restore from a backup: the edition's
 * provisioner made an empty project of the same kind in the owner's service on
 * the other server (its row is `$copyId`), and this job
 *
 * 1. `backup`: takes a fresh whole backup of the source into the project's
 *    remote backup store ({@see CrossServerBackups::storeOf()});
 * 2. `wait`: follows that backup on the source's Engine;
 * 3. `fill`: has the other Engine attach the store, inspect the backup
 *    ({@see CrossServerRestore::onto()}) and fill the empty project from it
 *    (`PUT /projects/{u}/source` with a `backup` source);
 * 4. `poll`: follows the fill's task, then sets again what the restore does
 *    not bring back and tells the user, as {@see WatchCopyJob} does for a copy
 *    within a server.
 *
 * The backup is deleted when the copy ends. A failed copy leaves nothing
 * behind: the empty project is deleted on the other server and its row goes.
 * While that project's own create still runs the Engine refuses the delete,
 * so the `discard` stage asks again until it goes.
 *
 * Each step is its own short job; a transport failure, a 5xx or a busy project
 * is asked again with backoff until the wall-clock cap.
 */
final class CopyAcrossServersJob implements ChangesOutsideThePanel, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    public const STAGE_BACKUP = 'backup';

    public const STAGE_WAIT = 'wait';

    public const STAGE_FILL = 'fill';

    public const STAGE_POLL = 'poll';

    public const STAGE_DISCARD = 'discard';

    /** A backup and a restore, each of which may take as long as a copy. */
    public const WALL_CLOCK_SECONDS = 7200;

    private const POLL_SECONDS = 5;

    private const BUSY_SECONDS = 10;

    /**
     * @param  int  $sourceId  the copied project
     * @param  int  $copyId  the empty project on the other server
     * @param  int|null  $backupId  the source's backup, once started
     * @param  int|null  $taskId  the fill's task on the other Engine, once started
     * @param  string|null  $purpose  null: the Client Area's Copy; {@see WatchCopyJob::PURPOSE_CLONE} for an Admin Area clone
     * @param  int|null  $readerId  the other Engine's container that reads the backup's store, once attached
     */
    public function __construct(
        public readonly int $sourceId,
        public readonly int $copyId,
        public readonly string $stage = self::STAGE_BACKUP,
        public readonly ?int $backupId = null,
        public readonly ?int $taskId = null,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        public readonly ?string $purpose = null,
        public readonly ?int $readerId = null,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer, CrossServerBackups $cross, CrossServerRestore $restore): void
    {
        $source = Application::query()->find($this->sourceId);
        $copy = Application::query()->find($this->copyId);
        if ($this->stage === self::STAGE_DISCARD) {
            if ($copy !== null) {
                $this->discard($copy);
            }

            return;
        }
        if ($source === null || $copy === null) {
            // One of the two was deleted meanwhile: nothing is left to fill or to tell.
            if ($source !== null) {
                $this->dropBackup($source);
            }
            if ($copy !== null) {
                $this->discard($copy);
            }

            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->fail($source, $copy, Payload::string(__('client-area::general.copy_timed_out')));

            return;
        }

        match ($this->stage) {
            self::STAGE_BACKUP => $this->startBackup($source, $copy, $cross, $startedAt),
            self::STAGE_WAIT => $this->awaitBackup($source, $copy, $startedAt),
            self::STAGE_FILL => $this->fill($source, $copy, $restore, $startedAt),
            default => $this->poll($source, $copy, $restore, $synchronizer, $startedAt),
        };
    }

    /**
     * Safety net: any unexpected exception still ends the CA spinner and
     * leaves no empty project behind.
     */
    public function failed(?Throwable $exception = null): void
    {
        if ($this->stage === self::STAGE_DISCARD) {
            return;
        }

        $source = Application::query()->find($this->sourceId);
        $copy = Application::query()->find($this->copyId);
        if ($source !== null && $copy !== null) {
            $this->fail($source, $copy, Payload::string(__('client-area::general.copy_failed')));
        }
    }

    private function startBackup(Application $source, Application $copy, CrossServerBackups $cross, int $startedAt): void
    {
        $container = $cross->storeOf($source);
        if ($container === null) {
            $this->fail($source, $copy, Payload::string(__('client-area::general.other_server_local')));

            return;
        }

        try {
            $backup = (new BackupsApi($source->engine()))->create($source->engineProject(), [
                'container' => (string) $container,
                'files' => true,
                'databases' => true,
                'note' => Payload::string(__('client-area::general.copy_backup_note')),
            ]);
        } catch (EngineUnavailableException) {
            $this->again(self::STAGE_BACKUP, null, null, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500 || ProjectsApi::isBusy($e)) {
                $this->again(self::STAGE_BACKUP, null, null, $startedAt, ProjectsApi::isBusy($e) ? 0 : $this->hiccupAttempt + 1, self::BUSY_SECONDS);

                return;
            }
            $this->fail($source, $copy, self::backupNotStarted(EngineErrors::message($e)));

            return;
        } catch (EngineException|EngineValidationException $e) {
            $this->fail($source, $copy, self::backupNotStarted(EngineErrors::message($e)));

            return;
        }

        $backupId = Payload::int($backup['id'] ?? null);
        if ($backupId === null) {
            $this->fail($source, $copy, self::backupNotStarted(''));

            return;
        }

        $this->again(self::STAGE_WAIT, $backupId, null, $startedAt, 0);
    }

    private function awaitBackup(Application $source, Application $copy, int $startedAt): void
    {
        $backupId = (int) $this->backupId;
        try {
            $backup = (new BackupsApi($source->engine()))->show($source->engineProject(), $backupId);
        } catch (EngineUnavailableException) {
            $this->again(self::STAGE_WAIT, $backupId, null, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->again(self::STAGE_WAIT, $backupId, null, $startedAt, $this->hiccupAttempt + 1);

                return;
            }
            $this->fail($source, $copy, self::backupFailed(EngineErrors::message($e)));

            return;
        } catch (EngineException|EngineValidationException $e) {
            $this->fail($source, $copy, self::backupFailed(EngineErrors::message($e)));

            return;
        }

        $status = Payload::nullableString(Payload::object($backup['async_status'] ?? null)['backup'] ?? null);
        if ($status === 'completed') {
            $this->again(self::STAGE_FILL, $backupId, null, $startedAt, 0, 0);

            return;
        }
        if ($status === 'failed') {
            $this->fail($source, $copy, self::backupFailed(Payload::string($backup['error'] ?? '')));

            return;
        }

        $this->again(self::STAGE_WAIT, $backupId, null, $startedAt, 0);
    }

    private function fill(Application $source, Application $copy, CrossServerRestore $restore, int $startedAt): void
    {
        $backupId = (int) $this->backupId;
        try {
            $stored = $restore->onto(new BackupSource($source, $backupId), $copy->engine_id)->stored;
        } catch (ValidationException $e) {
            $this->fail($source, $copy, self::firstMessage($e));

            return;
        } catch (EngineUnavailableException) {
            $this->again(self::STAGE_FILL, $backupId, null, $startedAt, $this->hiccupAttempt + 1);

            return;
        }
        if ($stored === null) {
            $this->fail($source, $copy, Payload::string(__('client-area::general.copy_failed')));

            return;
        }

        try {
            $task = Payload::object((new ProjectsApi($copy->engine()))->attachStoredBackup($copy->engineProject(), $stored->source())->json('data'));
        } catch (EngineUnavailableException) {
            $this->again(self::STAGE_FILL, $backupId, null, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            // The empty project's own create may still run: asked again. A
            // store the Engine cannot read is a 502 of its own, not a hiccup.
            $coded = StoredBackupFailure::knows(StoredBackupRefusal::code($e));
            if (! $coded && ($e->engineStatus >= 500 || ProjectsApi::isBusy($e))) {
                $this->again(self::STAGE_FILL, $backupId, null, $startedAt, ProjectsApi::isBusy($e) ? 0 : $this->hiccupAttempt + 1, self::BUSY_SECONDS);

                return;
            }
            $this->fail($source, $copy, StoredBackupFailure::refusal($e));

            return;
        } catch (EngineValidationException|ProjectProtectedException $e) {
            $this->fail($source, $copy, StoredBackupFailure::refusal($e));

            return;
        } catch (EngineException $e) {
            report($e);
            $this->fail($source, $copy, EngineErrors::message($e));

            return;
        }

        $taskId = Payload::int($task['id'] ?? null);
        if ($taskId === null) {
            $this->fail($source, $copy, Payload::string(__('client-area::general.copy_failed')));

            return;
        }

        $this->again(self::STAGE_POLL, $backupId, $taskId, $startedAt, 0, self::POLL_SECONDS, $stored->containerId);
    }

    private function poll(Application $source, Application $copy, CrossServerRestore $restore, ApplicationSynchronizer $synchronizer, int $startedAt): void
    {
        $taskId = (int) $this->taskId;
        try {
            $task = $copy->engine()->task($taskId);
        } catch (EngineUnavailableException) {
            $this->again(self::STAGE_POLL, $this->backupId, $taskId, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->again(self::STAGE_POLL, $this->backupId, $taskId, $startedAt, $this->hiccupAttempt + 1);

                return;
            }
            $this->fail($source, $copy, EngineErrors::message($e));

            return;
        } catch (EngineException|EngineValidationException $e) {
            $this->fail($source, $copy, EngineErrors::message($e));

            return;
        }

        $status = Payload::nullableString($task['status'] ?? null);
        if ($status === 'queued' || $status === 'running') {
            $this->again(self::STAGE_POLL, $this->backupId, $taskId, $startedAt, 0);

            return;
        }
        if ($status !== 'completed') {
            // failed or cancelled: the Engine put the project back to empty.
            $this->fail($source, $copy, StoredBackupFailure::task($task) ?? Payload::string(__('client-area::general.copy_failed')));

            return;
        }

        $this->finish($source, $copy, $restore, $synchronizer);
    }

    /**
     * The copy is in place: mirror it, set again what the restore left out,
     * tell the user as a copy within a server does, and drop the backup.
     */
    private function finish(Application $source, Application $copy, CrossServerRestore $restore, ApplicationSynchronizer $synchronizer): void
    {
        try {
            $project = (new ProjectsApi($copy->engine()))->show($copy->engineProject());
            $copy = $synchronizer->mirror($copy->engine_id, $project) ?? $copy;
        } catch (EngineException|EngineValidationException $e) {
            // The next sync mirrors it; the copy itself is made.
            report($e);
        }
        if ($copy->type === null || $copy->type === Application::TYPE_CUSTOM) {
            $copy->forceFill(['type' => $source->type ?? $copy->type])->save();
        }

        // What the restore left out and the panel can set again (the PHP
        // version). What stays out is told where the copy was asked for (the
        // answer's `meta`), not here: the user hears of a copy onto another
        // server exactly as of one within a server.
        if ($this->backupId !== null && $this->readerId !== null) {
            $restore->settle($copy, ['container' => $this->readerId, 'project' => (string) $source->engine_username, 'backup' => $this->backupId]);
        }
        $this->dropBackup($source);

        $held = false;
        if (WatchCopyJob::isWordPress($source, $copy)) {
            // Only the Client Area's Copy tells the user; an Admin Area clone has nothing to hold.
            $siteCreated = new WordPressSiteCreated($copy, WordPressSiteCreated::COPY, $this->purpose === null ? WatchCopyJob::FINISHED_TYPE : null);
            event($siteCreated);
            $held = $siteCreated->finishedNotificationHeld();
        }
        if ($this->purpose === null && ! $held) {
            ClientAreaNotificationRequested::dispatch($copy, WatchCopyJob::FINISHED_TYPE, includeInstance: true);
        }
        ProjectCopyEnded::dispatch($source, (string) $copy->engine_username, $copy, null, $this->purpose);
    }

    /**
     * The copy failed: nothing of it stays. The Client Area's Copy tells the
     * user on the original project; an Admin Area clone never tells the
     * original's owner. Both end with `ProjectCopyEnded`.
     */
    private function fail(Application $source, Application $copy, string $message): void
    {
        // The other server refused the source's backup for its PostgreSQL
        // databases (`restore_into_pgsql_unsupported`, at the inspect, the
        // fill or its task): the user asked for a copy, not a restore.
        if ($message === EngineText::PGSQL_BACKUP) {
            $message = EngineText::PGSQL_COPY;
        }
        $username = (string) $copy->engine_username;
        $this->discard($copy);
        $this->dropBackup($source);

        if ($this->purpose === null) {
            ClientAreaNotificationRequested::dispatch($source, WatchCopyJob::FAILED_TYPE, message: $message, isError: true);
        }
        ProjectCopyEnded::dispatch($source, $username, null, $message, $this->purpose);
    }

    /**
     * Delete the empty project on the other server and its row. A project
     * the Engine no longer has is gone already; one it cannot delete right
     * now is asked again, and one it refuses keeps its row, so it stays
     * visible and deletable.
     */
    private function discard(Application $copy): void
    {
        try {
            (new ProjectsApi($copy->engine()))->delete($copy->engineProject());
        } catch (EngineUnavailableException $e) {
            $this->discardAgain($e, $this->discardAttempt() + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                match (true) {
                    ProjectsApi::isBusy($e) => $this->discardAgain($e, 0),
                    $e->engineStatus >= 500 => $this->discardAgain($e, $this->discardAttempt() + 1),
                    default => report($e),
                };

                return;
            }
        } catch (EngineException|EngineValidationException|ProjectProtectedException $e) {
            report($e);

            return;
        }

        MirrorRow::forget($copy);
    }

    /**
     * The discard has its own wall clock: the copy may have ended by running
     * into the first one.
     */
    private function discardAgain(EngineException $refusal, int $hiccupAttempt): void
    {
        $startedAt = $this->stage === self::STAGE_DISCARD ? $this->startedAt : now()->getTimestamp();
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            report($refusal);

            return;
        }

        $this->again(self::STAGE_DISCARD, null, null, $startedAt, $hiccupAttempt, self::BUSY_SECONDS);
    }

    private function discardAttempt(): int
    {
        return $this->stage === self::STAGE_DISCARD ? $this->hiccupAttempt : 0;
    }

    /** Delete the backup the copy was made from, on the Engine that took it; a failure is only reported. */
    private function dropBackup(Application $source): void
    {
        if ($this->backupId === null) {
            return;
        }

        try {
            (new BackupsApi($source->engine()))->delete($source->engineProject(), $this->backupId);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                report($e);
            }
        } catch (EngineException|EngineValidationException $e) {
            report($e);
        }
    }

    private static function backupNotStarted(string $detail): string
    {
        return trim(Payload::string(__('client-area::general.copy_backup_not_started')).' '.EngineText::sanitize($detail));
    }

    private static function backupFailed(string $detail): string
    {
        return trim(Payload::string(__('client-area::general.copy_backup_failed')).' '.EngineText::sanitize($detail));
    }

    private static function firstMessage(ValidationException $e): string
    {
        $message = $e->validator->errors()->first();

        return $message !== '' ? $message : Payload::string(__('client-area::general.copy_failed'));
    }

    private function again(string $stage, ?int $backupId, ?int $taskId, int $startedAt, int $hiccupAttempt, int $wait = self::POLL_SECONDS, ?int $readerId = null): void
    {
        $delay = EnginePoll::delay($hiccupAttempt, $wait);

        self::dispatch($this->sourceId, $this->copyId, $stage, $backupId, $taskId, $startedAt, $hiccupAttempt, $this->purpose, $readerId ?? $this->readerId)
            ->delay(now()->addSeconds($delay));
    }
}
