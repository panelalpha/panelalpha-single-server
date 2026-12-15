<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_pull`: the latest commits pulled to a project.
 */
final class GitPullTool extends RouteTool
{
    public const string NAME = 'git_pull';

    public const string ROUTE = 'client-area.projects.git.pull';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Pull',
            'description' => 'Pull the latest commits of a project\'s branch to the server.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'strategy' => ['type' => 'string', 'enum' => ['ff', 'force', 'push_first'], 'description' => '`ff` fast-forward only, `force` drops the server\'s own changes, `push_first` pushes them first.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
