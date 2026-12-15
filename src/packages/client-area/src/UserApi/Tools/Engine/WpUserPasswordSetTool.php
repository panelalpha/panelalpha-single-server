<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_user_password_set`: the Engine's
 * `PUT /projects/{username}/wp/users/{user}/password`.
 */
final class WpUserPasswordSetTool extends EngineTool
{
    public const string NAME = 'wp_user_password_set';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/users/{user}/password';

    public const array BODY = [
        'password' => 'password',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a WordPress user password',
            'description' => 'Sets the password to a value the caller provides. There is no named operation that generates a password and prints it. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'user' => [
                    'description' => 'WordPress user login or ID.',
                    'type' => 'string',
                ],
                'password' => [
                    'minLength' => 8,
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'user',
                'password',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
