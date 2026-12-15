<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_status`: a project's git repository, branch and state.
 */
final class GitStatusTool extends RouteTool
{
    public const string NAME = 'git_status';

    public const string ROUTE = 'client-area.projects.git.show';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s git state',
            'description' => 'Read a project\'s git repository: its URL, branch, last commit, auto-deploy and whether the server copy drifted from it.',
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
