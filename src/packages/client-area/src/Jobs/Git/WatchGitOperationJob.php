<?php

namespace PanelAlpha\ClientArea\Jobs\Git;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Models\GitOperation;
use PanelAlpha\ClientArea\Projects\GitOperationSettlement;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Settles one accepted-but-queued git operation: a deploy-managed checkout
 * answers a `202 + Task` to `POST git/pull|revert`, so
 * {@see \PanelAlpha\ClientArea\Projects\GitService} records the operation
 * `in_progress` with the task id and dispatches this job. It polls the task
 * like {@see \PanelAlpha\ClientArea\Jobs\Application\WatchApplicationTaskJob}
 * but fires no CA notification, since pull/revert answer synchronously in the CA.
 *
 * The row carries ids, not models; the project may be deleted while the task
 * runs. An Engine hiccup only delays the next poll; the 1 h cap ends the row
 * failed.
 */
final class WatchGitOperationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** One poll per dispatch; the worker timeout is the Engine HTTP timeout. */
    public int $tries = 1;

    public int $timeout = 60;

    /** Hard wall-clock cap from the first poll. */
    public const WALL_CLOCK_SECONDS = 3600;

    public const QUEUE = 'engine-tasks';

    private const POLL_SECONDS = 3;

    /**
     * @param  int  $startedAt  unix time of the first poll (0 = this dispatch is the first)
     * @param  int  $hiccupAttempt  consecutive Engine hiccups, for the backoff step
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly int $operationId,
        public readonly int $taskId,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(EngineResolver $engines): void
    {
        $application = Application::query()->find($this->applicationId);
        $operation = GitOperation::query()->find($this->operationId);
        if ($application === null || $operation === null) {
            // The project (or the row) is gone; nothing left to settle.
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        try {
            $task = $engines->forEngine($application->engine_id)->task($this->taskId);
        } catch (EngineUnavailableException) {
            $this->retryLater($startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                // The task is gone: treat as failed.
                $this->fail($operation, null);

                return;
            }

            if ($e->engineStatus >= 500) {
                $this->retryLater($startedAt, $this->hiccupAttempt + 1);

                return;
            }

            $this->fail($operation, EngineErrors::message($e));

            return;
        }

        $status = Payload::string($task['status'] ?? '');

        if (! in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            $this->retryLater($startedAt, 0);

            return;
        }

        // The same settlement a lost watcher's row gets when the Git page is read
        // (`GitOperationLog::history()`), so both paths write one row shape.
        GitOperationSettlement::settle($application, $operation, $task);
    }

    /**
     * Safety net: an unexpected exception must still end the in_progress row.
     */
    public function failed(?Throwable $exception = null): void
    {
        $operation = GitOperation::query()->find($this->operationId);
        if ($operation === null) {
            return;
        }

        $this->fail($operation, null);
    }

    private function fail(GitOperation $operation, ?string $message): void
    {
        $operation->forceFill([
            'status' => GitOperation::STATUS_FAILED,
            'error_message' => $message,
        ])->save();
    }

    /**
     * Re-dispatch the next poll. A running task polls after POLL_SECONDS; an
     * Engine hiccup backs off 3, 6, 12 … up to 60 s. Both stop at the
     * wall-clock cap and fail the row instead.
     */
    private function retryLater(int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $operation = GitOperation::query()->find($this->operationId);
            if ($operation !== null) {
                $this->fail($operation, null);
            }

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch(
            $this->applicationId,
            $this->operationId,
            $this->taskId,
            $startedAt,
            $hiccupAttempt,
        )->delay(now()->addSeconds($delay));
    }
}
