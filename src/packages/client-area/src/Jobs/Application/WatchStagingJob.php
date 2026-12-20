<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Events\QuietEngineFailures;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\ClientArea\Tasks\EngineTaskWarnings;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Throwable;

/**
 * Follows an Engine staging copy: the destination's
 * `details.async_status.staging` flips from `running` to `completed` or
 * `failed` + `details.error`. A failed copy is deleted on the Engine, so a 404
 * counts as failed too, and the copy task is then the only record of why.
 *
 * A finished copy of a WordPress site stays `pending` until its WordPress
 * answers with its version (read into the cache the project answers carry),
 * so the staging turns `active` with its version in one step, as a new
 * install does; a site that does not answer within READY_WAIT_SECONDS is
 * made active without it.
 *
 * The notification carries the staging as `instance`. Engine hiccups
 * re-dispatch with backoff until the wall-clock cap; `failed()` is the safety
 * net that always ends the CA spinner.
 */
final class WatchStagingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    public const FINISHED_TYPE = 'user.instance.create_staging_finished';

    public const FAILED_TYPE = 'user.instance.create_staging_failed';

    /** Hard wall-clock cap from the staging's creating marker. */
    public const WALL_CLOCK_SECONDS = 3600;

    private const POLL_SECONDS = 3;

    /** The longest a re-dispatch may delay a poll. */
    public const BACKOFF_MAX_SECONDS = EnginePoll::BACKOFF_MAX_SECONDS;

    /** How long a finished copy waits for its WordPress to answer with its version. */
    public const READY_WAIT_SECONDS = 120;

    /** Why a staging copy failed when its watcher stopped without an outcome. */
    public const string WATCHER_STOPPED = 'The staging watcher stopped.';

    /**
     * A `staging_creating_at` older than the wall-clock cap plus the maximum
     * backoff is stale (the watcher was lost): the marker is ignored so the row
     * may be deleted, retried or dropped by a sync again. The marker is set
     * just before the watcher is dispatched, so it stands in for `startedAt`.
     */
    public const STALE_AFTER_SECONDS = self::WALL_CLOCK_SECONDS + self::BACKOFF_MAX_SECONDS;

    public function __construct(
        public readonly int $stagingId,
        public readonly int $taskId = 0,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        public readonly int $parentId = 0,
        // The staging's Engine username, carried so a row deleted mid-copy can
        // still render its name in a notification `html_text`.
        public readonly string $stagingUsername = '',
        // When a poll first saw the copy completed: the wait for its
        // WordPress counts from there.
        public readonly int $completedAt = 0,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        $staging = Application::query()->find($this->stagingId);
        if ($staging === null) {
            $this->notifyParentOfLostStaging();

            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        $project = $this->readProject($staging, $startedAt);
        if ($project === null) {
            return;
        }

        $details = Payload::object($project['details'] ?? null);
        $status = self::copyStatus($details);

        if (! in_array($status, ['completed', 'failed'], true)) {
            $this->retryLater($staging, $startedAt, 0);

            return;
        }

        $staging = $synchronizer->mirror($staging->engine_id, $project) ?? $staging;

        if ($status === 'completed') {
            $this->finishOnceWordPressAnswers($staging, $startedAt);

            return;
        }

        $this->finish($staging, false, Payload::nullableString($details['error'] ?? null), confirmedFailure: true);
    }

    /**
     * The staging's Engine project; null when this attempt ends here (retried
     * or finished). A 422 (EngineClient throws this for every Engine 422) did
     * not prove the copy failed: it ends the creating marker and marks the row
     * failed, but leaves the failed marker unset, so the delete still reaches
     * the Engine.
     *
     * @return array<string, mixed>|null
     */
    private function readProject(Application $staging, int $startedAt): ?array
    {
        try {
            return (new ProjectsApi($staging->engine()))->show($staging->engineProject());
        } catch (EngineUnavailableException) {
            $this->retryLater($staging, $startedAt, $this->hiccupAttempt + 1);
        } catch (EngineRequestException $e) {
            $this->afterRefusedRead($staging, $startedAt, $e);
        } catch (EngineValidationException $e) {
            $this->finish($staging, false, EngineErrors::message($e));
        }

        return null;
    }

    /**
     * A 5xx is retried. A 404 means the Engine deleted the failed destination
     * (Jobs/CreateStaging), so the failure is confirmed. Any other sub-500
     * answer (403/409/…) did not prove the copy failed: it ends the creating
     * marker but must not set the failed one, so the delete still reaches the
     * Engine.
     */
    private function afterRefusedRead(Application $staging, int $startedAt, EngineRequestException $e): void
    {
        if ($e->engineStatus >= 500) {
            $this->retryLater($staging, $startedAt, $this->hiccupAttempt + 1);

            return;
        }

        $this->finish(
            $staging,
            false,
            $e->engineStatus === 404
                ? ($this->failureFromTask($staging) ?? 'The staging project is gone.')
                : EngineErrors::message($e),
            confirmedFailure: $e->engineStatus === 404,
        );
    }

    /**
     * The copy's `details.async_status.staging`: `completed` or `failed` end
     * it; running / pending / queued or not recorded yet keep it polling.
     *
     * @param  array<string, mixed>  $details
     */
    private static function copyStatus(array $details): ?string
    {
        $async = Payload::object($details['async_status'] ?? null);

        return Payload::nullableString($async['staging'] ?? null);
    }

    /**
     * The CA copies the notification's `instance` into the sub-instance, so the
     * fresh mirror is presented, not the row as the job started with; the
     * creating marker keeps it `pending` (ApplicationSynchronizer). The finish
     * waits up to READY_WAIT_SECONDS for the copied WordPress to answer.
     */
    private function finishOnceWordPressAnswers(Application $staging, int $startedAt): void
    {
        $completedAt = $this->completedAt > 0 ? $this->completedAt : now()->getTimestamp();
        if (! $this->wordPressAnswers($staging) && now()->getTimestamp() < $completedAt + self::READY_WAIT_SECONDS) {
            self::dispatch($this->stagingId, $this->taskId, $startedAt, 0, $this->parentId, $this->stagingUsername, $completedAt)
                ->delay(now()->addSeconds(self::POLL_SECONDS));

            return;
        }

        $this->finish($staging, true, $this->copyWarnings($staging));
    }

    /**
     * Safety net: an unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $staging = Application::query()->find($this->stagingId);
        if ($staging === null) {
            return;
        }

        // The watcher stopped without recording an outcome: end the creating
        // marker and mark the row failed so it is not pinned forever - but do
        // not set the confirmed-failure marker, so a delete still reaches the
        // Engine.
        $update = [];
        if ($staging->staging_creating_at !== null) {
            $update['staging_creating_at'] = null;
        }
        if ($staging->status !== 'failed') {
            $update['status'] = 'failed';
            // The project shows why next to its status.
            $update['staging_create_error'] = self::WATCHER_STOPPED;
        }
        if ($update !== []) {
            $staging->forceFill($update)->save();
        }

        ClientAreaNotificationRequested::dispatch($staging, self::FAILED_TYPE, message: self::WATCHER_STOPPED, isError: true);
    }

    /**
     * Why the deleted destination failed: the Engine removes the destination
     * on failure, so only its copy task carries the error (`details.error`,
     * `Jobs/CreateStaging::failed`). Null when the task is gone too.
     */
    private function failureFromTask(Application $staging): ?string
    {
        $task = $this->copyTask($staging);

        return $task === null ? null : EngineTaskError::message($task);
    }

    /**
     * What the finished copy warns about, for its notification: the source's
     * cron jobs it got disabled, the domains it did not get. Null when it
     * warns about nothing or its task cannot be read.
     */
    private function copyWarnings(Application $staging): ?string
    {
        $task = $this->copyTask($staging);
        $warnings = $task === null ? [] : EngineTaskWarnings::of($task);

        return $warnings === [] ? null : implode(' ', $warnings);
    }

    /**
     * The copy task (`Jobs/CreateStaging`: `details.error` on failure,
     * `details.warnings` on success); null when it is not known or gone.
     *
     * @return array<string, mixed>|null
     */
    private function copyTask(Application $staging): ?array
    {
        if ($this->taskId <= 0) {
            return null;
        }

        try {
            return $staging->engine()->task($this->taskId);
        } catch (EngineException $e) {
            report($e);

            return null;
        }
    }

    private function finish(
        Application $staging,
        bool $ok,
        ?string $message,
        bool $confirmedFailure = false,
    ): void {
        if ($ok) {
            self::recordCopied($staging);
        } else {
            self::recordFailed($staging, $message, $confirmedFailure);
        }

        $message = is_string($message) && $message !== '' ? $message : null;

        if ($ok && $this->isWordPress($staging)) {
            WordPressSiteCreated::dispatch($staging, WordPressSiteCreated::STAGING);
        }
        ClientAreaNotificationRequested::dispatch($staging, $ok ? self::FINISHED_TYPE : self::FAILED_TYPE, message: $message, isError: ! $ok);
    }

    /**
     * A finished copy is no longer "creating", and a retry that worked clears
     * the panel-owned failure marker. The marker held the row `pending`; it
     * takes the Engine's status now, in the same write, so it turns `active`
     * with its version already read.
     */
    private static function recordCopied(Application $staging): void
    {
        $update = [];
        if ($staging->staging_create_failed_at !== null || $staging->staging_creating_at !== null || $staging->staging_create_error !== null) {
            $update = ['staging_create_failed_at' => null, 'staging_creating_at' => null, 'staging_create_error' => null];
        }
        if ($staging->status === 'pending') {
            $engineStatus = Payload::nullableString(Payload::object($staging->engine_payload)['status'] ?? null);
            $update['status'] = $engineStatus !== null && $engineStatus !== '' ? $engineStatus : 'active';
        }
        if ($update !== []) {
            $staging->forceFill($update)->save();
        }
    }

    /**
     * The failed marker is panel-owned state the sync reads: it is set only
     * when the Engine itself confirmed the failure (a 404 or
     * `async_status.staging = failed`). A cap or any other error ends the
     * creating marker and marks the row failed without it, so a delete goes to
     * the Engine instead of being handled locally. The reason stays with the
     * row: the Engine drops a failed destination, and the project shows why
     * next to its status (`RunState::warnings()`), not only in the
     * notification. No sync reads the dropped destination's end, so the
     * payload kept from the create (which says the copy still runs) is ended
     * too: the project must not show it next to `failed`.
     */
    private static function recordFailed(Application $staging, ?string $message, bool $confirmedFailure): void
    {
        $staging->forceFill([
            'status' => 'failed',
            'staging_create_failed_at' => $confirmedFailure ? now() : null,
            'staging_creating_at' => null,
            'staging_create_error' => is_string($message) && trim($message) !== '' ? $message : null,
            'engine_payload' => self::copyEnded($staging->engine_payload),
        ])->save();
    }

    /**
     * Whether the finished copy's WordPress answers: its version is read
     * into the cache the project answers carry ({@see ProjectWordPressDetails}).
     * A project that is not WordPress has nothing to wait for. The read is
     * quiet: a site that does not answer yet is no connection error for the
     * admins, and the next poll asks again.
     */
    private function wordPressAnswers(Application $staging): bool
    {
        if (! $this->isWordPress($staging)) {
            return true;
        }

        QuietEngineFailures::run(static function () use ($staging): void {
            app(ProjectWordPressDetails::class)->refresh($staging);
        });

        return ProjectWordPressDetails::knownVersion($staging) !== null;
    }

    /**
     * The staging's payload with its copy ended as failed
     * (`details.async_status.staging`).
     *
     * @return array<string, mixed>
     */
    private static function copyEnded(mixed $payload): array
    {
        $payload = Payload::object($payload);
        $details = Payload::object($payload['details'] ?? null);
        $async = Payload::object($details['async_status'] ?? null);
        $async['staging'] = 'failed';
        $details['async_status'] = $async;
        $payload['details'] = $details;

        return $payload;
    }

    /**
     * A staging is WordPress when the Engine says so, or – before its type was
     * read – when its live project is.
     */
    private function isWordPress(Application $staging): bool
    {
        if ($staging->type !== null) {
            return $staging->type === Application::TYPE_WORDPRESS;
        }

        $parentId = $staging->staging_of_id ?? ($this->parentId > 0 ? $this->parentId : null);

        return $parentId !== null
            && Application::query()->whereKey($parentId)->value('type') === Application::TYPE_WORDPRESS;
    }

    private function retryLater(Application $staging, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            // The cap did not confirm the failure (the copy may still be running
            // on the Engine), so no failed marker.
            $this->finish($staging, false, 'The staging copy did not finish in time.');

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch($this->stagingId, $this->taskId, $startedAt, $hiccupAttempt, $this->parentId, $this->stagingUsername)->delay(now()->addSeconds($delay));
    }

    /**
     * The staging row is gone (the user deleted it while the copy ran; the
     * synchronizer keeps a marked row, but not a deleted one): the parent's
     * recipients must still get `create_staging_failed` so the CA spinner
     * ends. When the parent is gone too there is nobody left to notify.
     */
    private function notifyParentOfLostStaging(): void
    {
        $parent = Application::query()->find($this->parentId);
        if ($parent === null) {
            return;
        }

        $message = $this->failureFromTask($parent) ?? 'The staging project is gone.';

        // The row was deleted while the copy ran. The notification's `instance`
        // must be the staging itself, not the live parent, because the CA marks
        // `instance.id` install-failed; present an unsaved staging while the
        // parent still owns the recipients.
        $staging = new Application;
        $staging->forceFill([
            'id' => $this->stagingId,
            'staging_of_id' => $parent->id,
            // The row is gone, so its name goes too: carry the staging's Engine
            // username in the job (fall back to the parent's name) so the
            // notification `html_text` names the staging.
            'engine_username' => $this->stagingUsername !== '' ? $this->stagingUsername : (string) $parent->name,
            'status' => 'failed',
            'staging_create_failed_at' => now(),
        ]);
        // Nothing to load: the row is gone and the presenter must not query for
        // it. The parent is handed over directly.
        $staging->setRelation('stagingOf', $parent);
        $staging->setRelation('applicationLabels', new EloquentCollection);
        $staging->setRelation('wordpressAsyncStatuses', new EloquentCollection);
        $staging->setRelation('stagings', new EloquentCollection);

        ClientAreaNotificationRequested::dispatch(
            $staging,
            self::FAILED_TYPE,
            message: $message,
            isError: true,
            recipients: $parent,
        );
    }
}
