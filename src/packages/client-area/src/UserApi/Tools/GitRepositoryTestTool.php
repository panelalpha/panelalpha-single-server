<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_repository_test`: whether the panel can read a git repository.
 */
final class GitRepositoryTestTool extends RouteTool
{
    public const string NAME = 'git_repository_test';

    public const string ROUTE = 'client-area.projects.test_git_url';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Test a repository',
            'description' => 'Test whether the panel can read a git repository, before a new project deploys it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s URL, HTTPS or SSH.'],
                    'token' => ['type' => 'string', 'description' => 'An access token for a private HTTPS repository.'],
                    'auth_type' => ['type' => 'string', 'enum' => ['pat'], 'description' => '`pat` when `token` is an access token for a private HTTPS repository; left out otherwise (the Engine takes no other value).'],
                ],
                'required' => ['repo_url'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
