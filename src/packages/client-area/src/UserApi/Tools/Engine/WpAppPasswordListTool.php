<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_app_password_list`: list application passwords for a WordPress user, the Engine's
 * `GET /projects/{username}/wp/users/{user}/application-passwords`.
 */
final class WpAppPasswordListTool extends EngineTool
{
    public const string NAME = 'wp_app_password_list';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    // The names and dates of a user's credentials: shown to whoever may create one.
    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/wp/users/{user}/application-passwords';

    public const array PATH = [
        'user' => 'user',
    ];

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List application passwords for a WordPress user',
            'description' => 'Lists application passwords for a WordPress user on the project\'s WordPress install. Optional `path` selects the install; omitted, the main domain document root is used.',
            'inputSchema' => self::input([
                'user' => [
                    'description' => 'WordPress user login or ID.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'user',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
