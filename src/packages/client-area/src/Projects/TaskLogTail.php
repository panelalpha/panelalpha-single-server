<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Carbon;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\DeployTaskTail;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * The end of an Engine task's log (`GET /tasks/{id}/logs`), in the line shape
 * a {@see DeployTaskTail} keeps.
 */
final class TaskLogTail
{
    /**
     * The Engine keeps the last 150 deploy-log lines of a failed deploy on
     * its task (`DeployLogTail::MAX_LINES`).
     */
    public const MAX_LINES = 150;

    /** Log pages (2000 lines each) read before giving up. */
    public const MAX_PAGES = 10;

    /**
     * @return list<array{ts: int, stage: string|null, level: string, msg: string}>
     *
     * @throws EngineException
     * @throws EngineValidationException
     */
    public static function read(Application $application, int $taskId): array
    {
        $api = new TasksApi($application->engine());
        $tail = [];
        $afterId = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $read = $api->logs($taskId, $afterId);
            foreach ($read['lines'] as $line) {
                $tail[] = [
                    'ts' => self::unixTime($line['created_at'] ?? null),
                    'stage' => Payload::nullableString($line['stage'] ?? null),
                    'level' => Payload::nullableString($line['level'] ?? null) ?? 'info',
                    'msg' => Payload::string($line['log'] ?? ''),
                ];
            }
            $tail = array_slice($tail, -self::MAX_LINES);

            if ($read['lines'] === [] || $read['next_after_id'] <= $afterId) {
                break;
            }
            $afterId = $read['next_after_id'];
        }

        return $tail;
    }

    /**
     * A line without a readable time gets the time it is read, from the app clock
     * (`now()`, not `time()`): a test that freezes the clock gets the same value.
     */
    private static function unixTime(mixed $value): int
    {
        $raw = Payload::nullableString($value);
        if ($raw === null || $raw === '') {
            return now()->getTimestamp();
        }

        try {
            return Carbon::parse($raw)->getTimestamp();
        } catch (Throwable) {
            return now()->getTimestamp();
        }
    }
}
