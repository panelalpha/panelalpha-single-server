<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_connect`: a repository connected to a project.
 */
final class GitConnectTool extends RouteTool
{
    public const string NAME = 'git_connect';

    public const string ROUTE = 'client-area.projects.git.connect';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Connect a repository',
            'description' => 'Connect a git repository to a project, by its URL (with a token for a private HTTPS one) or a stored repository\'s id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s URL, HTTPS or SSH.'],
                    'git_repository_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A stored repository\'s id, instead of `repo_url`.'],
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch to use.'],
                    'auth_type' => ['type' => 'string', 'enum' => ['pat'], 'description' => '`pat` when `token` is an access token for a private HTTPS repository; left out otherwise (the Engine takes no other value).'],
                    'token' => ['type' => 'string', 'description' => 'An access token for a private HTTPS repository.'],
                    'repair' => ['type' => 'boolean', 'description' => 'True to connect over an existing checkout.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
