<?php

namespace PanelAlpha\ClientArea\Tasks;

use Illuminate\Support\Carbon;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Projects\StagingService;
use PanelAlpha\ClientArea\Support\EngineText;

/**
 * One row of the Tasks view (`GET /api/community/tasks`): an Engine task with
 * the panel project it belongs to. Every edition's list ({@see \PanelAlpha\ClientArea\Contracts\TaskList})
 * answers this shape.
 */
final class TaskRow
{
    /** How long before the panel's install the create deploy it follows was queued. */
    private const int SETUP_WINDOW_SECONDS = 3600;

    /**
     * @param  array<string, mixed>  $task  an Engine task (`TaskSummaryResource`)
     * @param  Application|null  $project  the panel project of the task's `username`, when the user sees one
     * @param  int|string|null  $id  the id to present; the Engine's by default
     * @return array<string, mixed>
     */
    public static function present(array $task, ?Application $project, int|string|null $id = null): array
    {
        $username = self::string($task['username'] ?? null);
        $status = self::string($task['status'] ?? null) ?? '';
        $error = self::string(self::map($task['details'] ?? null)['error'] ?? null);
        $error = $status === 'failed' && $error !== null && $error !== '' ? EngineText::forClient(EngineText::redact($error)) : null;
        [$status, $error] = self::setup($task, $project, $status, $error);
        $finished = $task['completed_at'] ?? $task['failed_at'] ?? $task['cancelled_at'] ?? null;

        return [
            'id' => $id ?? $task['id'] ?? null,
            'action' => self::string($task['action'] ?? null),
            'push_direction' => self::pushDirection(self::string($task['action'] ?? null), $project),
            'job_type' => self::string($task['job_type'] ?? null),
            'status' => $status,
            'username' => $username,
            'project' => $project === null ? null : [
                'id' => $project->id,
                'name' => StagingService::displayName($project) ?: $username,
                'domain' => is_string($project->domain) && $project->domain !== '' ? $project->domain : null,
            ],
            'error' => $error,
            'queued_at' => $task['queued_at'] ?? null,
            'started_at' => $task['started_at'] ?? null,
            'finished_at' => $status === 'running' ? null : $finished,
        ];
    }

    /**
     * The Engine's create deploy ends before the panel's part of the setup:
     * the files a files onboarding waits for, or the WordPress install. Its
     * row follows that part, so it does not read completed for a site that is
     * not there.
     *
     * @param  array<string, mixed>  $task
     * @return array{0: string, 1: string|null}
     */
    private static function setup(array $task, ?Application $project, string $status, ?string $error): array
    {
        if ($project === null || $status !== 'completed' || ($task['action'] ?? null) !== 'deploy') {
            return [$status, $error];
        }
        if ($project->onboarding_files_at !== null) {
            return ['running', null];
        }

        $install = $project->wordpressInstall;
        $queued = self::string($task['queued_at'] ?? null);
        if (! $install instanceof WordPressInstall || $queued === null || $install->created_at === null) {
            return [$status, $error];
        }
        $queuedAt = Carbon::parse($queued);
        if ($queuedAt->gt($install->created_at) || $queuedAt->lt($install->created_at->copy()->subSeconds(self::SETUP_WINDOW_SECONDS))) {
            return [$status, $error];
        }

        return match ($install->status) {
            WordPressInstall::FAILED => ['failed', RunState::warnings($project)[0] ?? RunState::INSTALL_FAILED],
            WordPressInstall::FINISHED => [$status, $error],
            default => ['running', null],
        };
    }

    /**
     * Which way a staging push went, as the Engine names both `push`: its task
     * runs on the target project, so a staging copy was written from live
     * (`to_staging`) and a live project from its staging copy (`to_live`).
     * Null for any other action or a project the user does not see.
     */
    private static function pushDirection(?string $action, ?Application $project): ?string
    {
        if ($action !== 'push' || $project === null) {
            return null;
        }

        return $project->isStaging() ? 'to_staging' : 'to_live';
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
