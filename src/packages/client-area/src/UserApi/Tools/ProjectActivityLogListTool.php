<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Activity\ActivityLogService;

/**
 * `project_activity_log_list`: a project's activity log, as the Client Area's
 * Logs page lists it.
 */
final class ProjectActivityLogListTool extends RouteTool
{
    public const string NAME = 'project_activity_log_list';

    public const string ROUTE = 'client-area.projects.logs';

    public const string TOOLSET = 'deploy-log';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s activity',
            'description' => 'List what was done on a project and by whom, newest first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'search_term' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Words to look for.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Rows per page, at most 100.'],
                    'sort_by' => ['type' => 'string', 'enum' => array_keys(ActivityLogService::SORTABLE), 'description' => 'The column to sort by: the date (the default), the action, the request method or the IP address.'],
                    'sort_dir' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'description' => 'The sort direction.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
