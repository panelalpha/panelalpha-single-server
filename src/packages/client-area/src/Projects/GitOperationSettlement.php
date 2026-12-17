<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\GitOperation;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * What settles a git operation the Engine answered `202 + Task` for: the
 * completed/failed/cancelled task's outcome written into its `git_operations`
 * row, plus the head commit of a pull (the Engine rebuilt from it, so it is the
 * last deployed commit).
 *
 * Two callers, one behaviour:
 *
 * - {@see \PanelAlpha\ClientArea\Jobs\Git\WatchGitOperationJob} polls the task
 *   and settles it when it ends (the normal path);
 * - {@see GitOperationLog::history()} settles a row the watcher never ended
 *   ({@see self::settleStale()}): the job can be lost with a panel restart or a
 *   worker killed at its timeout.
 */
final class GitOperationSettlement
{
    /** A row must be this old before a read settles it: the watcher's next poll is seconds away. */
    public const int STALE_AFTER_MINUTES = 1;

    /** Rows one read settles at most, so a page load waits on the Engine only for a few. */
    public const int STALE_SETTLE_LIMIT = 5;

    private const array TERMINAL = ['completed', 'failed', 'cancelled'];

    /**
     * Settle the row from the Engine task, when the task has ended; a task still
     * running changes nothing (the watcher keeps polling it).
     *
     * @param  array<string, mixed>  $task
     */
    public static function settle(Application $application, GitOperation $operation, array $task): void
    {
        $status = Payload::string($task['status'] ?? '');
        if (! in_array($status, self::TERMINAL, true)) {
            return;
        }

        if ($status === 'completed') {
            self::success($application, $operation);

            return;
        }

        $operation->forceFill([
            'status' => $status === 'cancelled' ? GitOperation::STATUS_CANCELLED : GitOperation::STATUS_FAILED,
            'error_message' => EngineTaskError::message($task),
        ])->save();
    }

    /**
     * Settle the rows of this project a lost watcher left `in_progress`, reading
     * their Engine tasks. A row reads at most once per call and only after
     * {@see self::STALE_AFTER_MINUTES}: the watcher's own poll is seconds away,
     * and an Engine hiccup leaves the row for the next read.
     */
    public static function settleStale(Application $application): void
    {
        $stale = GitOperation::query()
            ->where('application_id', $application->id)
            ->where('status', GitOperation::STATUS_IN_PROGRESS)
            ->whereNotNull('engine_task_id')
            ->where('created_at', '<=', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->orderByDesc('id')
            ->limit(self::STALE_SETTLE_LIMIT)
            ->get();

        foreach ($stale as $operation) {
            $taskId = Payload::int($operation->engine_task_id);
            if ($taskId === null) {
                continue;
            }

            try {
                $task = $application->engine()->task($taskId);
            } catch (EngineRequestException $e) {
                // The task is gone: treat as failed, as the watcher does.
                if ($e->engineStatus === 404) {
                    $operation->forceFill([
                        'status' => GitOperation::STATUS_FAILED,
                        'error_message' => null,
                    ])->save();
                }

                continue;
            } catch (EngineException) {
                // The Engine cannot be read now: the next page load tries again.
                continue;
            }

            self::settle($application, $operation, Payload::object($task));
        }
    }

    private static function success(Application $application, GitOperation $operation): void
    {
        $commit = self::headCommit($application);
        $attributes = $commit === null ? [] : GitOperation::commitAttributes($commit);

        $operation->forceFill([
            'status' => GitOperation::STATUS_SUCCESS,
            'error_message' => null,
        ] + $attributes)->save();

        // A completed pull left the checkout at this head; the Engine rebuilt
        // from it, so it is the last deployed commit. Revert and change branch
        // do not move the deployed commit here.
        if ($attributes !== [] && $operation->action === GitOperation::ACTION_PULL) {
            DeployedCommit::store($application, $attributes);
        }
    }

    /**
     * The newest commit of the checkout (Engine `git/commits` is newest-first),
     * or null when the Engine cannot read it.
     *
     * @return array<string, mixed>|null
     */
    public static function headCommit(Application $application): ?array
    {
        try {
            $rows = (new ProjectsApi($application->engine()))->gitCommits($application->engineProject(), $application->gitBranch(), 1);
        } catch (EngineException $e) {
            report($e);

            return null;
        }

        return $rows[0] ?? null;
    }
}
