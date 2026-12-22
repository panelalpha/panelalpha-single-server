<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\ProjectPushed;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Projects\WordPressSiteName;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Throwable;

/**
 * Follows an Engine staging push. The push 202 carries a top-level `task_id`,
 * so the job polls that task until it is terminal, then mirrors the target
 * project and notifies the CA (`user.instance.push_to_live_finished|failed`
 * or the staging pair). The notification names the source project. Without
 * a task id the push cannot be followed, so it fails closed.
 *
 * A transport failure or a 5xx on the task re-dispatches with backoff until
 * the wall-clock cap; `failed()` always ends the CA spinner.
 */
final class WatchPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    /** Hard wall-clock cap. */
    public const WALL_CLOCK_SECONDS = 3600;

    private const POLL_SECONDS = 3;

    /**
     * Whether the target was named after the site title that the pushed
     * database replaces ({@see WordPressSiteName}); null when the push takes no
     * database. Not promoted, so an already queued job reads null.
     */
    public ?bool $siteNamed = null;

    public function __construct(
        public readonly int $sourceId,
        public readonly int $targetId,
        public readonly string $finishedType,
        public readonly string $failedType,
        public readonly int $taskId = 0,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        ?bool $siteNamed = null,
    ) {
        $this->siteNamed = $siteNamed;
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        // The push's target is no longer being replaced once this watcher
        // stops following it ({@see ProjectReplaceMark}).
        if (! $this->follow($synchronizer)) {
            ProjectReplaceMark::end($this->targetId);
        }
    }

    /**
     * One poll of the push task. The Engine always records the push as a
     * task; with no id there is no record of when it ended, so it fails
     * closed.
     *
     * @return bool true when the watcher was re-dispatched to poll again
     */
    private function follow(ApplicationSynchronizer $synchronizer): bool
    {
        $target = Application::query()->find($this->targetId);
        $source = Application::query()->find($this->sourceId);
        if ($target === null || $source === null) {
            return false;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        if ($this->taskId <= 0) {
            $this->notifyFailed($source, 'The Engine did not return a push task.');

            return false;
        }

        $task = $this->readTask($source, $target, $startedAt);
        if (is_bool($task)) {
            return $task;
        }

        $status = Payload::nullableString($task['status'] ?? null);

        if ($status === 'queued' || $status === 'running') {
            return $this->retryLater($source, $target, $startedAt, 0);
        }

        self::mirrorTarget($synchronizer, $target);

        if ($status === 'completed') {
            if ($this->siteNamed !== null) {
                app(WordPressSiteName::class)->replaced($target->refresh(), $this->siteNamed);
            }
            $this->announcePushed($source, $target);

            return false;
        }

        $this->notifyFailed($source, self::failureOf($task, $status));

        return false;
    }

    /**
     * The push task, or, when this poll ends here, whether the watcher was
     * re-dispatched. An Engine hiccup (no answer, a 5xx) is not a push
     * failure.
     *
     * @return array<string, mixed>|bool
     */
    private function readTask(Application $source, Application $target, int $startedAt): array|bool
    {
        try {
            return $target->engine()->task($this->taskId);
        } catch (EngineUnavailableException) {
            return $this->retryLater($source, $target, $startedAt, $this->hiccupAttempt + 1);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                return $this->retryLater($source, $target, $startedAt, $this->hiccupAttempt + 1);
            }

            $this->notifyFailed($source, EngineErrors::message($e));

            return false;
        } catch (EngineException $e) {
            report($e);
            $this->notifyFailed($source, EngineErrors::message($e));

            return false;
        }
    }

    /**
     * The transfer is over: the target is mirrored so the source's presented
     * push state is fresh before the CA is notified. A mirror hiccup is
     * reported but must not re-fail a push the Engine already recorded as
     * terminal.
     */
    private static function mirrorTarget(ApplicationSynchronizer $synchronizer, Application $target): void
    {
        try {
            $project = (new ProjectsApi($target->engine()))->show($target->engineProject());
            $synchronizer->mirror($target->engine_id, $project);
        } catch (EngineException $e) {
            report($e);
        }
    }

    /**
     * The CA notification names the **source** project.
     */
    private function announcePushed(Application $source, Application $target): void
    {
        ClientAreaNotificationRequested::dispatch($source, $this->finishedType, includeInstance: true);
        RefreshProjectScreenshotJob::dispatch($target->id);
        ProjectPushed::dispatch($source, $target);
    }

    /**
     * Why a push ended failed, cancelled or in a terminal status this panel
     * does not know; an empty Engine error is dropped.
     *
     * @param  array<string, mixed>  $task
     */
    private static function failureOf(array $task, ?string $status): ?string
    {
        $details = Payload::object($task['details'] ?? null);
        $message = Payload::nullableString($details['error'] ?? null);
        if ($message === null && $status === 'cancelled') {
            $message = 'The push was cancelled.';
        }

        return $message !== null && $message !== '' ? $message : null;
    }

    private function notifyFailed(Application $source, ?string $message): void
    {
        ClientAreaNotificationRequested::dispatch($source, $this->failedType, message: $message, isError: true);
    }

    /**
     * Safety net: any unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        ProjectReplaceMark::end($this->targetId);

        $source = Application::query()->find($this->sourceId);
        if ($source === null) {
            return;
        }

        ClientAreaNotificationRequested::dispatch($source, $this->failedType, message: 'The push watcher stopped.', isError: true);
    }

    private function retryLater(Application $source, Application $target, int $startedAt, int $hiccupAttempt): bool
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            ClientAreaNotificationRequested::dispatch($source, $this->failedType, message: 'The push did not finish in time.', isError: true);

            return false;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch($this->sourceId, $this->targetId, $this->finishedType, $this->failedType, $this->taskId, $startedAt, $hiccupAttempt, $this->siteNamed)
            ->delay(now()->addSeconds($delay));

        return true;
    }
}
