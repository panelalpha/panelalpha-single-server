<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_history_list`: the git operations run on a project (pulls, pushes,
 * branch changes).
 */
final class GitHistoryListTool extends RouteTool
{
    public const string NAME = 'git_history_list';

    public const string ROUTE = 'client-area.projects.git.logs';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s git operations',
            'description' => 'List the git operations run on a project (pulls, pushes, reverts, branch changes), newest first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Rows per page, at most 100.'],
                    'sort_by' => ['type' => 'string', 'description' => 'The column to sort by.'],
                    'sort_dir' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'description' => 'The sort direction.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
