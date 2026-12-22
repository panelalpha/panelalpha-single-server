<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;

/**
 * `task_list`: one project's tasks on its Engine, newest first, whoever
 * started them (the Client Area, the API or the Engine itself): the Engine's
 * task list for the project's username.
 */
final class TaskListTool extends TaskTool
{
    public const string NAME = 'task_list';

    public const string ROUTE_PATH = '/tasks';

    public const bool LISTED = true;

    /** The Engine's own page size limit. */
    private const int MAX_PER_PAGE = 200;

    /** Longer than any status list, action or ISO 8601 time the Engine takes. */
    private const int MAX_FILTER_LENGTH = 100;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s tasks',
            'description' => 'List one project\'s tasks, newest first: deploys, backups, restores and the other work its server runs for it, whoever started it. Each has its `id` (for task_get, task_log_list and task_cancel), `status` (queued, running, completed, failed or cancelled) and `action`.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    // Bounded: the filters go into the Engine's query string, and a huge one would be refused
                    // as a URL too long, not as a field error.
                    'status' => ['type' => 'string', 'maxLength' => self::MAX_FILTER_LENGTH, 'description' => 'Only tasks in these statuses: a comma list of queued, running, completed, failed, cancelled, or `active` for queued and running.'],
                    'action' => ['type' => 'string', 'maxLength' => self::MAX_FILTER_LENGTH, 'description' => 'Only tasks of this action, for example deploy or backup.'],
                    'since' => ['type' => 'string', 'maxLength' => self::MAX_FILTER_LENGTH, 'description' => 'Only tasks updated at or after this time (ISO 8601).'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $filters = ['username' => (string) $project->engine_username, 'scope' => 'all'];
        foreach (['status', 'action', 'since'] as $key) {
            $value = Payload::nullableString($call->arguments[$key] ?? null);
            if ($value !== null && $value !== '') {
                $filters[$key] = $value;
            }
        }
        $perPage = Payload::int($call->arguments['per_page'] ?? null);
        if ($perPage !== null) {
            $filters['per_page'] = max(1, min(self::MAX_PER_PAGE, $perPage));
        }
        $page = Payload::int($call->arguments['page'] ?? null);
        if ($page !== null) {
            $filters['page'] = max(1, $page);
        }

        $list = $this->tasks($project)->list($filters);

        return NativeAnswer::ofProject(['tasks' => array_map(self::forClient(...), $list['tasks']), 'page' => $filters['page'] ?? 1, 'last_page' => $list['last_page'], 'total' => $list['total']], $project);
    }
}
