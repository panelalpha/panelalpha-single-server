<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_branches`: the branches of a project's repository.
 */
final class GitBranchesTool extends RouteTool
{
    public const string NAME = 'git_branches';

    public const string ROUTE = 'client-area.projects.git.branches';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s branches',
            'description' => 'List the branches of a project\'s repository.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
