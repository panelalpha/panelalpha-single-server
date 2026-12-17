<?php

namespace PanelAlpha\ClientArea\Provisioning;

use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;

/**
 * Waits in the caller's process until the Engine really made a project and
 * mirrors it, as the old panel's synchronous create did. The files domain step
 * does not wait here (its create can queue behind other deploys for minutes;
 * {@see \PanelAlpha\ClientArea\Jobs\Application\FollowFilesCreateJob} follows
 * it). A caller that needs the project before it can go on (a Git connect
 * that met a busy 409) waits with {@see self::waitForTask()}.
 *
 * The Engine's `POST /projects` is async (`202 + Task`, `ProjectCreator::queue`),
 * so the panel polls `GET tasks/{id}?after_id=` and then fetches the finished
 * project (`GET projects/{u}`) exactly like WatchApplicationTaskJob follows a
 * task.
 *
 * Outcomes:
 *  - a definite Engine failure (task failed/cancelled, or an error other than a
 *    connect/timeout or 5xx) and an exhausted budget answer **422 keyed
 *    `domain`** with the Engine message (or the "still being created" text);
 *    never 502/503/504, which the CA treats as a lost response;
 *  - Engine hiccups (connection error, 5xx) are retried inside the budget;
 *  - a create answer without a task id is not "finished": it answers 422 keyed
 *    `domain`;
 *  - the budget is the caller's deadline, from its request start and
 *    EngineClient::LONG_TIMEOUT_SECONDS, so it stays below the route's
 *    nginx/php-fpm headroom;
 *  - polls use `Sleep` (faked in tests) at a pinned 3 s and carry the Task's
 *    `next_after_id`.
 */
final class ProvisionWaiter
{
    /** Seconds between polls while the create task runs. */
    public const POLL_SECONDS = 3;

    /**
     * The budget text the CA shows when the create is still running. The
     * en-dash is deliberate.
     */
    public const STILL_CREATING = 'The project is still being created – try again in a minute.';

    /**
     * A create answer with no task id cannot be followed and does not prove the
     * project exists.
     */
    public const NO_TASK = 'The Engine did not return a task for the project creation.';

    private const CREATE_FAILED = 'The Engine could not create the project.';

    public function __construct(private readonly ApplicationSynchronizer $synchronizer) {}

    /**
     * Wait for the create task and mirror the finished project, for a caller
     * that needs the project to exist, such as a Git connect that met a busy
     * 409 on a project the wizard just created.
     *
     * @param  int  $deadline  unix time the wait must end by; the caller derives
     *                         it from its request start and
     *                         EngineClient::LONG_TIMEOUT_SECONDS
     *
     * @throws ValidationException a failed/cancelled task or an exhausted budget
     */
    public function waitForTask(Application $application, ?int $taskId, int $deadline): Application
    {
        return $this->follow($application, $taskId, $deadline);
    }

    /**
     * @throws ValidationException a failed/cancelled task or an exhausted budget
     */
    private function follow(Application $application, ?int $taskId, int $deadline): Application
    {
        if ($taskId === null || $taskId <= 0) {
            // No task to follow; a create answer without an id is not proof the
            // project exists. Marking it here would let the CA
            // adopt a half-created project on a lost response.
            throw ValidationException::withMessages(['domain' => [self::NO_TASK]]);
        }

        $afterId = 0;

        while (true) {
            $task = $this->retrying(static fn (): array => $application->engine()->task($taskId, $afterId), $deadline);

            $status = Payload::string($task['status'] ?? '');
            $afterId = Payload::int($task['next_after_id'] ?? $afterId) ?? $afterId;

            if ($status === 'completed') {
                return $this->retrying(fn (): Application => $this->mirrorFinished($application), $deadline);
            }

            if (in_array($status, ['failed', 'cancelled'], true)) {
                throw ValidationException::withMessages(['domain' => [EngineTaskError::message($task) ?? self::CREATE_FAILED]]);
            }

            $this->guardBudget($deadline);
            Sleep::sleep(self::POLL_SECONDS);
        }
    }

    /**
     * The call's answer: a connection error or 5xx is retried inside the
     * budget, any other Engine failure is definite.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws ValidationException a definite failure or an exhausted budget
     */
    private function retrying(callable $call, int $deadline): mixed
    {
        while (true) {
            try {
                return $call();
            } catch (EngineUnavailableException) {
                // A hiccup is not a failure.
            } catch (EngineValidationException|EngineRequestException $e) {
                if ($e instanceof EngineValidationException || $e->engineStatus < 500) {
                    throw ValidationException::withMessages(['domain' => [EngineText::forClient(EngineErrors::message($e))]]);
                }
            }

            $this->guardBudget($deadline);
            Sleep::sleep(self::POLL_SECONDS);
        }
    }

    /**
     * The finished project as the Engine sees it (a project created for the
     * files source is a DinD project; its `details` carry the template the
     * container gates read).
     */
    private function mirrorFinished(Application $application): Application
    {
        $project = (new ProjectsApi($application->engine()))->show($application->engineProject());

        return $this->synchronizer->mirror($application->engine_id, $project) ?? $application;
    }

    /**
     * @throws ValidationException when the wall-clock budget is used up
     */
    private function guardBudget(int $deadline): void
    {
        if (now()->getTimestamp() >= $deadline) {
            throw ValidationException::withMessages(['domain' => [self::STILL_CREATING]]);
        }
    }
}
