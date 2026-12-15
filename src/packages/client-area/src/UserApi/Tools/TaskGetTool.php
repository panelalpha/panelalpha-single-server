<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\UserApi\NativeAnswer;

/**
 * `task_get`: one of a project's tasks with the first page of its log.
 */
final class TaskGetTool extends TaskTool
{
    public const string NAME = 'task_get';

    public const string ROUTE_PATH = '/tasks/{id}';

    public const bool LISTED = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a task',
            'description' => 'Get one of a project\'s tasks: its `status` (queued, running, completed, failed or cancelled), what it does and the first page of its log. Poll it until the status is completed, failed or cancelled; read the rest of a long log with task_log_list.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => self::projectName(), 'id' => self::taskId()],
                'required' => ['name', 'id'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);

        return NativeAnswer::ofProject($this->task($call, $project), $project);
    }
}
