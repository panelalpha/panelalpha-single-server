<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * Refuses a queued WordPress action (a plugin, theme or core update) up front
 * with the busy 409 its synchronous siblings get from the Engine. Queued on a
 * busy project it would be accepted and fail a moment later, with a "failed"
 * notification for work that could never start.
 *
 * Busy is what the Engine's own WordPress routes refuse beside
 * (`ProjectRebuild::assertIdle()`): a backup, restore, deploy or copy of the
 * project, a copy made from it, and a push in its staging pair. Any other task
 * (a certificate order, a database export) lets a WordPress write through there
 * and here.
 */
final class ProjectBusyGuard
{
    /** Engine jobs that hold the project they are filed under. */
    private const array HOLDS_ITS_PROJECT = [
        'CreateBackup', 'RestoreBackup', 'RestoreBackupInto',
        'DeployProject', 'RebuildProject', 'ApplyEnvVars',
        'CopyProject', 'FillProject', 'CreateStaging', self::PUSH,
    ];

    /** Engine jobs that also hold the project they read, named in `details.source` or `details.from`. */
    private const array HOLDS_ITS_SOURCE = ['CopyProject', 'FillProject', 'CreateStaging', self::PUSH];

    private const string PUSH = 'PushState';

    /** The Engine's largest page. */
    private const int TASKS = 200;

    /**
     * @throws EngineRequestException 409
     */
    public function refuseWhileBusy(Application $application): void
    {
        if ($this->busy($application)) {
            throw new EngineRequestException(409, EngineText::SAFE_REFUSAL);
        }
    }

    /** An Engine that cannot list its tasks counts as idle: the queued action meets it and reports why. */
    private function busy(Application $application): bool
    {
        try {
            $tasks = (new TasksApi($application->engine()))->list(['status' => 'active', 'scope' => 'all', 'per_page' => self::TASKS])['tasks'];
        } catch (EngineException $e) {
            report($e);

            return false;
        }

        $project = (string) $application->engine_username;
        $pair = self::stagingPair($application);
        foreach ($tasks as $task) {
            $job = Str::afterLast(Payload::string($task['job_type'] ?? null), '\\');
            if (self::holds($task, $job, $project) || ($job === self::PUSH && in_array($task['username'] ?? null, $pair, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private static function holds(array $task, string $job, string $project): bool
    {
        if (($task['username'] ?? null) === $project && in_array($job, self::HOLDS_ITS_PROJECT, true)) {
            return true;
        }
        $details = Payload::object($task['details'] ?? null);

        return in_array($job, self::HOLDS_ITS_SOURCE, true)
            && in_array($project, [$details['source'] ?? null, $details['from'] ?? null], true);
    }

    /**
     * The Engine names of the project's staging copies and, for a copy, of its live project.
     *
     * @return list<string>
     */
    private static function stagingPair(Application $application): array
    {
        return array_map(
            static fn (Application $side): string => (string) $side->engine_username,
            [...$application->stagings->all(), ...array_filter([$application->stagingOf])],
        );
    }
}
