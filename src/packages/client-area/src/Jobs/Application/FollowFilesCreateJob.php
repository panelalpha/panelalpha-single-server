<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionWaiter;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * Follows the Engine create task of a files-source domain step after the
 * request answered: the Engine queues the create behind every other deploy,
 * so the step answers once the Engine accepted it and this job does the rest:
 *
 *  - `completed`: the row is marked `onboarding_files_at` (the marker the
 *    upload and the deploy require) and the finished project is mirrored; a
 *    mirror hiccup polls again, a definite mirror failure is reported and
 *    left to the next sync, the marker stays;
 *  - `failed`/`cancelled`, a task that is gone or any other definite refusal:
 *    nothing is marked;
 *  - an Engine hiccup only delays the next poll; the wall-clock cap ends the
 *    follow.
 *
 * While the job follows the task ({@see self::following()}), the onboarding
 * upload and deploy answer "still being created" and the installation reads
 * `in_progress`, which the Client Area waits on before it uploads the archive.
 */
final class FollowFilesCreateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** One poll per dispatch; the worker timeout is the Engine HTTP timeout. */
    public int $tries = 1;

    public int $timeout = 60;

    /** Hard wall-clock cap from the first poll. */
    public const int WALL_CLOCK_SECONDS = 3600;

    public const string QUEUE = 'engine-tasks';

    public const int POLL_SECONDS = 3;

    /**
     * @param  int  $startedAt  unix time of the first poll (0 = this dispatch is the first)
     * @param  int  $nextAfterId  Engine task log cursor to carry between polls
     * @param  int  $hiccupAttempt  consecutive Engine hiccups, for the backoff step
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly int $taskId,
        public readonly int $startedAt = 0,
        public readonly int $nextAfterId = 0,
        public readonly int $hiccupAttempt = 0,
    ) {
        $this->onQueue(self::QUEUE);
    }

    /**
     * Start following the create task of a project the files domain step just
     * created. A create answer without a task id cannot be followed and does
     * not prove the project exists, so it is refused rather than followed.
     *
     * @throws ValidationException the Engine answered no task
     */
    public static function begin(Application $application, ?int $taskId): void
    {
        if ($taskId === null || $taskId <= 0) {
            throw ValidationException::withMessages(['domain' => [ProvisionWaiter::NO_TASK]]);
        }

        // Before the dispatch: a synchronous queue runs the job at once, and its
        // end must clear the flag this sets.
        Cache::put(self::followingKey($application->id), $taskId, self::WALL_CLOCK_SECONDS + 600);

        self::dispatch($application->id, $taskId);
    }

    /**
     * Whether the panel still follows the files create of the project: the
     * Engine has not finished creating it, so it cannot take files yet.
     */
    public static function following(int $applicationId): bool
    {
        return Cache::has(self::followingKey($applicationId));
    }

    public static function followingKey(int $applicationId): string
    {
        return "client-area:files-create:{$applicationId}";
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            // The project is gone; nobody waits for it.
            $this->end();

            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        try {
            $task = $application->engine()->task($this->taskId, $this->nextAfterId);
        } catch (EngineUnavailableException) {
            $this->retryLater($startedAt, $this->nextAfterId, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($startedAt, $this->nextAfterId, $this->hiccupAttempt + 1);

                return;
            }

            // A task that is gone or any other refusal is definite.
            $this->end();

            return;
        } catch (EngineValidationException|EngineException) {
            $this->end();

            return;
        }

        $status = Payload::string($task['status'] ?? '');
        $nextAfterId = Payload::int($task['next_after_id'] ?? $this->nextAfterId) ?? $this->nextAfterId;

        if ($status === 'completed') {
            // The completed create task is what proves the project exists: mark
            // it before the mirror read, so a failed read never leaves it out of
            // files onboarding.
            if ($application->onboarding_files_at === null) {
                $application->forceFill(['onboarding_files_at' => now()])->save();
            }

            $this->mirror($application, $synchronizer, $startedAt, $nextAfterId);

            return;
        }

        if (in_array($status, ['failed', 'cancelled'], true)) {
            $this->end();

            return;
        }

        $this->retryLater($startedAt, $nextAfterId, 0);
    }

    /**
     * Safety net: an unexpected exception must not leave the project reading
     * as "being created" until the flag expires.
     */
    public function failed(?Throwable $exception = null): void
    {
        $this->end();
    }

    /**
     * Mirror the finished project (a files project is a DinD project; its
     * `details` carry the template the archive upload reads).
     */
    private function mirror(Application $application, ApplicationSynchronizer $synchronizer, int $startedAt, int $nextAfterId): void
    {
        try {
            $project = (new ProjectsApi($application->engine()))->show($application->engineProject());
            $synchronizer->mirror($application->engine_id, $project);
        } catch (EngineUnavailableException) {
            $this->retryLater($startedAt, $nextAfterId, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($startedAt, $nextAfterId, $this->hiccupAttempt + 1);

                return;
            }
            report($e);
        } catch (EngineValidationException|EngineException $e) {
            // The marker is set; the next sync brings the rest.
            report($e);
        }

        $this->end();
    }

    /**
     * Re-dispatch the next poll: after POLL_SECONDS while the Engine answers,
     * backing off while it does not. The wall-clock cap ends the follow.
     */
    private function retryLater(int $startedAt, int $nextAfterId, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->end();

            return;
        }

        self::dispatch($this->applicationId, $this->taskId, $startedAt, $nextAfterId, $hiccupAttempt)
            ->delay(now()->addSeconds(EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS)));
    }

    private function end(): void
    {
        Cache::forget(self::followingKey($this->applicationId));
    }
}
