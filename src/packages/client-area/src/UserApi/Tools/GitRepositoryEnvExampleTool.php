<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_repository_env_example`: the `.env.example` of a git repository.
 */
final class GitRepositoryEnvExampleTool extends RouteTool
{
    public const string NAME = 'git_repository_env_example';

    public const string ROUTE = 'client-area.projects.preview_env';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a repository\'s .env.example',
            'description' => 'Read the environment variables a git repository\'s `.env.example` expects, before a new project deploys it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s URL, HTTPS or SSH.'],
                    'token' => ['type' => 'string', 'description' => 'An access token for a private HTTPS repository.'],
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
