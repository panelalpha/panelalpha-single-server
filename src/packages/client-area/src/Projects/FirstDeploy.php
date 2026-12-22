<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The Engine's first deploy of a project, which creates what a WordPress
 * install fills.
 */
final class FirstDeploy
{
    public const string NOT_SET_UP = 'The server could not finish setting up this project. Delete it and create the site again.';

    /** The tasks that set a project up; the newest one says how that ended. */
    private const array SETUP_JOBS = ['DeployProject', 'RebuildProject'];

    /**
     * Why it failed with none succeeding since: the project was never set up,
     * as {@see RunState} shows it. A deploy a reboot cut short counts too,
     * though only the deploy log records it, and so does a create that failed
     * before the account existed, which only its task records. Null when it did
     * not fail; empty when the Engine recorded no reason.
     *
     * The synced copy may predate the failure (the server was down when it
     * happened), so the Engine is asked.
     *
     * @throws EngineUnavailableException
     */
    public static function failure(Application $application): ?string
    {
        try {
            $project = (new ProjectsApi($application->engine()))->show($application->engineProject());
        } catch (EngineRequestException|EngineValidationException $e) {
            report($e);
            $project = [];
        }
        $current = $project === [] ? $application : (clone $application)->forceFill(['engine_payload' => $project]);
        if (RunState::firstDeployFailed($current)) {
            return Payload::string(Payload::object(($current->engine_payload ?? [])['details'] ?? null)['error'] ?? null);
        }

        return RunState::nothingDeployed($current) ? self::failedSetupTask($application) : null;
    }

    /**
     * @throws EngineUnavailableException
     */
    private static function failedSetupTask(Application $application): ?string
    {
        try {
            $tasks = (new TasksApi($application->engine()))->list(['scope' => 'all', 'username' => (string) $application->engine_username])['tasks'];
        } catch (EngineRequestException|EngineValidationException $e) {
            report($e);

            return null;
        }

        $newest = collect($tasks)->first(static fn (array $task): bool => in_array(Str::afterLast(Payload::string($task['job_type'] ?? null), '\\'), self::SETUP_JOBS, true));
        if ($newest === null || ! in_array($newest['status'] ?? null, ['failed', 'cancelled'], true)) {
            return null;
        }

        return EngineText::friendly(Payload::string(Payload::object($newest['details'] ?? null)['error'] ?? null)) ?? self::NOT_SET_UP;
    }
}
