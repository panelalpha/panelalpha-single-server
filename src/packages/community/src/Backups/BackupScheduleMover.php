<?php

namespace PanelAlpha\Community\Backups;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Points the automatic backup schedules that use a store the panel is
 * letting go of at another store, keeping each schedule's times, retention
 * and contents. Otherwise those backups keep going to the store the owner
 * removed, and the Engine never lets its container be deleted.
 */
final class BackupScheduleMover
{
    /**
     * @return int how many schedules were moved
     */
    public function move(BackupsApi $api, int $engineId, int $from, string $to): int
    {
        $moved = 0;
        Application::query()
            ->excludingSelf()
            ->where('engine_id', $engineId)
            ->whereNotNull('engine_username')
            ->chunkById(100, function ($applications) use ($api, $from, $to, &$moved): void {
                foreach ($applications as $application) {
                    if ($application instanceof Application && $this->moveOne($api, $application, $from, $to)) {
                        $moved++;
                    }
                }
            });

        return $moved;
    }

    /**
     * A project the Engine cannot answer for keeps its schedule; the next
     * cleanup of unused stores tries it again.
     */
    private function moveOne(BackupsApi $api, Application $application, int $from, string $to): bool
    {
        try {
            $schedule = $api->schedule($application->engineProject());
            if ($schedule === null || Payload::int($schedule['container_id'] ?? null) !== $from) {
                return false;
            }
            $api->updateSchedule($application->engineProject(), self::movedTo($schedule, $to));
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array{container: string, cron: string, keep_last?: int, files: bool, databases: bool, enabled: bool}
     */
    private static function movedTo(array $schedule, string $container): array
    {
        $keepLast = Payload::int($schedule['keep_last'] ?? null);

        return [
            'container' => $container,
            'cron' => Payload::string($schedule['cron'] ?? ''),
            ...($keepLast === null ? [] : ['keep_last' => $keepLast]),
            'files' => Payload::bool($schedule['files'] ?? null) ?? true,
            'databases' => Payload::bool($schedule['databases'] ?? null) ?? true,
            'enabled' => Payload::bool($schedule['enabled'] ?? null) ?? true,
        ];
    }
}
