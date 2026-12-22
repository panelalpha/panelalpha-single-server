<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;

/**
 * `task_log_list`: one page of a project's task log, after a cursor.
 */
final class TaskLogListTool extends TaskTool
{
    public const string NAME = 'task_log_list';

    public const string ROUTE_PATH = '/tasks/{id}/logs';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a task\'s log',
            'description' => 'Read one page of a project\'s task log, oldest first: `lines` and the `next_after_id` to pass as `after_id` for the next page. Start at 0.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'id' => self::taskId(),
                    'after_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Only log lines with an id above this; the `next_after_id` of the previous page.'],
                ],
                'required' => ['name', 'id'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $task = $this->task($call, $project);
        $afterId = max(0, Payload::int($call->arguments['after_id'] ?? null) ?? 0);

        $page = $this->tasks($project)->logs(Payload::int($task['id'] ?? null) ?? 0, $afterId);
        $page['lines'] = EngineText::logLinesForClient($page['lines']);

        return NativeAnswer::ofProject(['id' => $task['id'] ?? null, 'status' => $task['status'] ?? null, ...$page], $project);
    }
}
