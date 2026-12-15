<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_update_credentials`: the access token a project's repository is read
 * with.
 */
final class GitUpdateCredentialsTool extends RouteTool
{
    public const string NAME = 'git_update_credentials';

    public const string ROUTE = 'client-area.projects.git.credentials';

    public const string TOOLSET = 'git';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a repository\'s credentials',
            'description' => 'Change the access token a project\'s repository is read with.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'token' => ['type' => 'string', 'description' => 'The new access token.'],
                    'auth_type' => ['type' => 'string', 'enum' => ['pat'], 'description' => '`pat` when `token` is an access token for a private HTTPS repository; left out otherwise (the Engine takes no other value).'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
