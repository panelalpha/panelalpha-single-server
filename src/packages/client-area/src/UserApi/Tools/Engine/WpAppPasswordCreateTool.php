<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_app_password_create`: create an application password for a WordPress user, the Engine's
 * `POST /projects/{username}/wp/users/{user}/application-passwords`.
 */
final class WpAppPasswordCreateTool extends EngineTool
{
    public const string NAME = 'wp_app_password_create';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/users/{user}/application-passwords';

    public const array PATH = [
        'user' => 'user',
    ];

    public const array BODY = [
        'name' => 'app_name',
        'app_id' => 'app_id',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create an application password for a WordPress user',
            'description' => 'Creates an application password. The plaintext secret is returned once in this response only. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'user' => [
                    'description' => 'WordPress user login or ID.',
                    'type' => 'string',
                ],
                'app_name' => [
                    'description' => 'Unique application name. Example: myapp. Sent to the API as `name`.',
                    'type' => 'string',
                    'maxLength' => 255,
                ],
                'app_id' => [
                    'description' => 'Optional application ID to attribute to the password.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'user',
                'app_name',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
