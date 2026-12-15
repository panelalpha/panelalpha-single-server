<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_env_example_get`: the `.env.example` of a project's repository.
 */
final class GitEnvExampleTool extends RouteTool
{
    public const string NAME = 'git_env_example_get';

    public const string ROUTE = 'client-area.projects.git.env_example';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a repository\'s .env.example',
            'description' => 'Read the `.env.example` of a project\'s repository: the environment variables it expects.',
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
