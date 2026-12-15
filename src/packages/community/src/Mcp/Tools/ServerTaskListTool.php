<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_task_list`: the server's tasks, newest first.
 */
final class ServerTaskListTool extends RouteTool
{
    public const string NAME = 'server_task_list';

    public const string ROUTE = 'community.tasks.index';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the server\'s tasks',
            'description' => 'List the server\'s tasks across every site, newest first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'enum' => [15, 50, 100]],
                    'status' => ['type' => 'string', 'enum' => ['active', 'queued', 'running', 'completed', 'failed', 'cancelled']],
                    'action' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Only tasks of this action, for example `project_create`.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
