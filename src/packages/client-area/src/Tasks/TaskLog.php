<?php

namespace PanelAlpha\ClientArea\Tasks;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * One page of a task's log for the Tasks view (`GET /api/community/tasks/{id}/logs`),
 * read on the task's Engine once the {@see \PanelAlpha\ClientArea\Contracts\TaskList}
 * has said the user may see it. The row id is the list's: the Engine's task id,
 * or `"<engineId>:<taskId>"` where the panel has several Engines. A task the
 * Engine does not know, or one the user may not see, is the same 404.
 */
final class TaskLog
{
    /**
     * The Engine and task a row id names; null for a malformed one.
     *
     * @param  list<int>  $engineIds
     * @return array{int, int}|null
     */
    public static function parseId(string $id, array $engineIds, int $defaultEngineId): ?array
    {
        if (preg_match('/^(?:(\d+):)?(\d+)$/D', $id, $match) !== 1) {
            return null;
        }
        $taskId = (int) $match[2];
        if ($taskId < 1) {
            return null;
        }
        if ($match[1] === '') {
            // A plain id is a task of the only Engine; with several, the list always prefixes it.
            return count($engineIds) > 1 ? null : [$defaultEngineId, $taskId];
        }
        $engineId = (int) $match[1];

        return in_array($engineId, $engineIds, true) ? [$engineId, $taskId] : null;
    }

    /**
     * The task's status and one page of its log lines after `$afterId`, when
     * `$visible` accepts the Engine `username` of the task (null for a task of
     * no project).
     *
     * @param  callable(string|null): bool  $visible
     * @return array{id: string, status: string|null, lines: list<array<string, mixed>>, next_after_id: int}
     *
     * @throws ModelNotFoundException
     */
    public static function read(TasksApi $api, string $rowId, int $taskId, int $afterId, callable $visible): array
    {
        try {
            $task = $api->show($taskId);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                throw new ModelNotFoundException('Unknown task.');
            }

            throw $e;
        }

        if (! $visible(Payload::nullableString($task['username'] ?? null))) {
            throw new ModelNotFoundException('Unknown task.');
        }

        return [
            'id' => $rowId,
            'status' => Payload::nullableString($task['status'] ?? null),
            ...$api->logs($taskId, $afterId),
        ];
    }
}
