<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Tells the users of a project that its automatic backup ended. The Engine
 * runs the project's schedule itself as a backup task, so this reads each
 * Engine's backup tasks that ended since the last run and requests
 * `user.instance.automatic_backup.create_finished|failed` with the backup row
 * the Client Area lists, once per task. Every edition: Community keeps the
 * bell copy, the paid editions add the email.
 *
 * The first run of an Engine only records where to start, so the history of
 * an existing panel is not announced. A run reads back
 * {@see self::OVERLAP_MINUTES} before the last one (clock skew, late
 * updates); a task already announced is skipped.
 */
final class NotifyAutomaticBackupsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const FINISHED_TYPE = 'user.instance.automatic_backup.create_finished';

    public const FAILED_TYPE = 'user.instance.automatic_backup.create_failed';

    /** The setting holding where an Engine's next read starts. */
    public const CURSOR = 'client-area.automatic_backups.since.';

    /** The old failure text (`api/custom_validation.create_backup_failed`). */
    public const FAILED = 'The automatic backup could not be created.';

    /** The Engine's largest task page. */
    private const int PER_PAGE = 200;

    private const int OVERLAP_MINUTES = 5;

    /** How long an announced task is remembered: well past the overlap. */
    private const int SEEN_SECONDS = 86400;

    public int $tries = 1;

    /** The fast worker's: a run that does not finish resumes from its cursor. */
    public int $timeout = 120;

    /** A lost job row must not block the next run forever. */
    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'user-application:automatic-backups';
    }

    public function handle(EngineResolver $engines, EngineHealth $health, PanelSettings $settings): void
    {
        foreach ($engines->engineIds() as $engineId) {
            // A down Engine is skipped until its breaker closes; its cursor
            // stays, so nothing it ran meanwhile is lost.
            if ($health->isDown($engineId)) {
                continue;
            }

            try {
                $this->readEngine($engineId, $engines->forEngine($engineId), $settings);
            } catch (EngineException|EngineValidationException $e) {
                report($e);
            }
        }
    }

    private function readEngine(int $engineId, EngineClient $client, PanelSettings $settings): void
    {
        $startedAt = Carbon::now();
        $since = $settings->get(self::CURSOR.$engineId);
        $next = $startedAt->copy()->subMinutes(self::OVERLAP_MINUTES)->toIso8601String();

        if ($since === null || $since === '') {
            $settings->set(self::CURSOR.$engineId, $next);

            return;
        }

        $page = 1;
        do {
            $result = (new TasksApi($client))->list([
                'action' => 'backup',
                'status' => 'completed,failed,cancelled',
                'scope' => 'all',
                'since' => $since,
                'per_page' => self::PER_PAGE,
                'page' => $page,
            ]);
            foreach ($result['tasks'] as $task) {
                $this->announce($engineId, $client, $task);
            }
            $page++;
        } while ($page <= $result['last_page']);

        $settings->set(self::CURSOR.$engineId, $next);
    }

    /**
     * @param  array<string, mixed>  $task  an Engine TaskSummary
     */
    private function announce(int $engineId, EngineClient $client, array $task): void
    {
        $details = Payload::object($task['details'] ?? null);
        $taskId = Payload::int($task['id'] ?? null);
        $username = Payload::string($task['username'] ?? null);
        $backupId = Payload::int($details['backup_id'] ?? null);
        if (Payload::nullableString($details['kind'] ?? null) !== 'scheduled' || $taskId === null || $username === '' || $backupId === null) {
            return;
        }

        $application = Application::query()->excludingSelf()
            ->where('engine_id', $engineId)
            ->where('engine_username', $username)
            ->first();
        if ($application === null) {
            return;
        }

        // Once per task, also when two runs read it.
        if (! Cache::add('client-area:automatic-backup:'.$engineId.':'.$taskId, true, self::SEEN_SECONDS)) {
            return;
        }

        $failed = Payload::string($task['status'] ?? null) !== 'completed';
        $backup = $this->backup($client, $application, $backupId);
        $message = ! $failed ? null : (Payload::nullableString($backup['error'] ?? null)
            ?? Payload::nullableString($details['error'] ?? null)
            ?? self::FAILED);

        // The list's backup count and the frame's chip read the cached rows.
        RefreshProjectBackupsJob::dispatch($application->id)->onConnection('database');

        ClientAreaNotificationRequested::dispatch(
            $application,
            $failed ? self::FAILED_TYPE : self::FINISHED_TYPE,
            message: $message,
            extra: ['backup' => $backup === null ? ['id' => $backupId] : app(BackupService::class)->present($backup)],
            isError: $failed,
            includeInstance: false,
        );
    }

    /**
     * The task's backup, or null when the Engine no longer has it (a failed
     * one it removed, or one deleted since).
     *
     * @return array<string, mixed>|null
     */
    private function backup(EngineClient $client, Application $application, int $backupId): ?array
    {
        try {
            return (new BackupsApi($client))->show($application->engineProject(), $backupId);
        } catch (EngineException|EngineValidationException) {
            return null;
        }
    }
}
