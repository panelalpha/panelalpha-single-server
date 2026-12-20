<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Projects\MirrorRow;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\ProjectCopyEnded;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Throwable;

/**
 * Follows a project copy made as a create (`POST /projects` with a `project`
 * source: `ProjectService::copy()`, the Admin Area's clone and the project
 * templates). The Engine answers a `CopyProject` task, which writes no
 * `deploy_id`, so this job polls the task until it is terminal. On `completed`
 * it mirrors the copy and notifies the CA with it
 * (`user.instance.installation_finished`); on `failed`/`cancelled` the Engine
 * has discarded the copy and the CA gets `installation_failed` on the
 * original project with the task's error.
 *
 * A transport failure or a 5xx on the task re-dispatches with backoff until
 * the wall-clock cap; `failed()` always ends the CA spinner.
 */
final class WatchCopyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public const QUEUE = 'engine-tasks';

    /** The Client Area's Copy ended with the copy. */
    public const FINISHED_TYPE = 'user.instance.installation_finished';

    /** The Client Area's Copy failed; told on the original project. */
    public const FAILED_TYPE = 'user.instance.installation_failed';

    /** An Admin Area clone into a user's service (New Project > Clone or Template). */
    public const PURPOSE_CLONE = 'clone';

    /** A project template's frozen copy: `template:<id>`. */
    public const PURPOSE_TEMPLATE = 'template:';

    /** Hard wall-clock cap. */
    public const WALL_CLOCK_SECONDS = 3600;

    private const POLL_SECONDS = 3;

    public function __construct(
        public readonly int $sourceId,
        public readonly string $copyUsername,
        public readonly int $taskId,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
        public readonly ?string $purpose = null,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        $source = Application::query()->find($this->sourceId);
        if ($source === null) {
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();

        $task = $this->readTask($source, $synchronizer, $startedAt);
        if ($task === null) {
            return;
        }

        $status = Payload::nullableString($task['status'] ?? null);

        if ($status === 'queued' || $status === 'running') {
            $this->retryLater($source, $startedAt, 0);

            return;
        }

        if ($status === 'completed') {
            $this->finish($source, $synchronizer, $startedAt);

            return;
        }

        $this->forgetCopy($source);
        $this->copyFailed($source, self::failureOf($task, $status));
    }

    /**
     * The copy task; null when this poll ends here. An Engine hiccup (no
     * answer, a 5xx) is not a copy failure. The Engine prunes terminal tasks,
     * so a 404 on the task does not prove the copy failed: the copy is the
     * truth, read once by finish() (a 404 there is the failure, a 5xx is
     * retried and any other 4xx stays a failure). Another 4xx on the task read
     * (an Engine 422 too) is not retried and does not mean the copy succeeded:
     * it is reported as a failure.
     *
     * @return array<string, mixed>|null
     */
    private function readTask(Application $source, ApplicationSynchronizer $synchronizer, int $startedAt): ?array
    {
        try {
            return $source->engine()->task($this->taskId);
        } catch (EngineUnavailableException) {
            $this->retryLater($source, $startedAt, $this->hiccupAttempt + 1);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($source, $startedAt, $this->hiccupAttempt + 1);
            } elseif ($e->engineStatus === 404) {
                $this->finish($source, $synchronizer, $startedAt);
            } else {
                $this->copyFailed($source, EngineErrors::message($e));
            }
        } catch (EngineValidationException $e) {
            $this->copyFailed($source, EngineErrors::message($e));
        } catch (EngineException $e) {
            report($e);
            $this->copyFailed($source, EngineErrors::message($e));
        }

        return null;
    }

    /**
     * Why a copy ended failed, cancelled or in a terminal status this panel
     * does not know (the Engine then discards the copy, so the pending row
     * recorded at the 202 would be a ghost project and is forgotten first).
     * Its error can name the account's home paths, which the CA must not see.
     *
     * @param  array<string, mixed>  $task
     */
    private static function failureOf(array $task, ?string $status): string
    {
        $details = Payload::object($task['details'] ?? null);
        $message = Payload::nullableString($details['error'] ?? null);
        if (($message === null || $message === '') && $status === 'cancelled') {
            $message = 'The copy was cancelled.';
        }

        return $message !== null && $message !== '' ? EngineText::sanitize($message) : 'The copy did not finish.';
    }

    /**
     * Safety net: any unexpected exception must still end the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $source = Application::query()->find($this->sourceId);
        if ($source === null) {
            return;
        }

        $this->copyFailed($source, 'The copy did not finish.');
    }

    /**
     * Mirror the finished copy; a mirror hiccup is retried like a poll, since
     * the CA needs the copy's row.
     */
    private function finish(Application $source, ApplicationSynchronizer $synchronizer, int $startedAt): void
    {
        $project = $this->readCopy($source, $startedAt);
        if ($project === null) {
            return;
        }

        $application = $synchronizer->mirror($source->engine_id, $project);
        if ($application === null) {
            $this->copyFailed($source, 'The Engine did not return the cloned project.');

            return;
        }

        $this->announceCopy($source, $application);
    }

    /**
     * The copy's Engine project; null when this attempt ends here. A 404
     * proves the copy is gone (a task 404 that led here, or a completed task
     * whose project the Engine no longer lists), so the pending row must not
     * stay either.
     *
     * @return array<string, mixed>|null
     */
    private function readCopy(Application $source, int $startedAt): ?array
    {
        try {
            return (new ProjectsApi($source->engine()))->show(new EngineProject($source->engine_id, $this->copyUsername));
        } catch (EngineUnavailableException) {
            $this->retryLater($source, $startedAt, $this->hiccupAttempt + 1);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->retryLater($source, $startedAt, $this->hiccupAttempt + 1);

                return null;
            }

            if ($e->engineStatus === 404) {
                $this->forgetCopy($source);
            }

            $this->copyFailed($source, EngineErrors::message($e));
        } catch (EngineValidationException $e) {
            $this->copyFailed($source, EngineErrors::message($e));
        }

        return null;
    }

    /**
     * A copy of a WordPress project made for a user (the Client Area's Copy,
     * an Admin Area clone or template) is a new site; a project template's own
     * frozen copy is not. Only the Client Area's Copy tells the user; an Admin
     * Area clone has nothing to hold.
     */
    private function announceCopy(Application $source, Application $application): void
    {
        $held = false;
        if (($this->purpose === null || $this->purpose === self::PURPOSE_CLONE) && self::isWordPress($source, $application)) {
            $siteCreated = new WordPressSiteCreated($application, WordPressSiteCreated::COPY, $this->purpose === null ? self::FINISHED_TYPE : null);
            event($siteCreated);
            $held = $siteCreated->finishedNotificationHeld();
        }
        if ($this->purpose === null && ! $held) {
            ClientAreaNotificationRequested::dispatch($application, self::FINISHED_TYPE, includeInstance: true);
        }
        ProjectCopyEnded::dispatch($source, $this->copyUsername, $application, null, $this->purpose);
    }

    /**
     * The copy is WordPress when the Engine says so, or – before its type was
     * read – when its source is.
     */
    public static function isWordPress(Application $source, Application $copy): bool
    {
        return $copy->type === Application::TYPE_WORDPRESS
            || ($copy->type === null && $source->type === Application::TYPE_WORDPRESS);
    }

    /**
     * The copy failed: the Client Area's Copy tells the user on the original
     * project; an Admin Area copy (a clone into another user's service, a
     * template) never tells the original's owner. Both end with
     * `ProjectCopyEnded`.
     */
    private function copyFailed(Application $source, string $message): void
    {
        if ($this->purpose === null) {
            ClientAreaNotificationRequested::dispatch($source, self::FAILED_TYPE, message: $message, isError: true);
        }
        ProjectCopyEnded::dispatch($source, $this->copyUsername, null, $message, $this->purpose);
    }

    /**
     * Drop the pending row recorded for the copy at the 202.
     * Used only when the Engine has discarded the copy (a failed/cancelled task)
     * or no longer lists it (a 404 on the project read); a copy that may still
     * exist keeps its row, and the next sync mirrors its real status.
     */
    private function forgetCopy(Application $source): void
    {
        $copy = Application::query()
            ->where('engine_id', $source->engine_id)
            ->where('engine_username', $this->copyUsername)
            ->first();
        if ($copy !== null) {
            MirrorRow::forget($copy);
        }
    }

    private function retryLater(Application $source, int $startedAt, int $hiccupAttempt): void
    {
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->copyFailed($source, 'The copy did not finish in time.');

            return;
        }

        $delay = EnginePoll::delay($hiccupAttempt, self::POLL_SECONDS);

        self::dispatch($this->sourceId, $this->copyUsername, $this->taskId, $startedAt, $hiccupAttempt, $this->purpose)
            ->delay(now()->addSeconds($delay));
    }
}
