<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_app_password_delete`: delete an application password for a WordPress user, the Engine's
 * `DELETE /projects/{username}/wp/users/{user}/application-passwords/{uuid}`.
 */
final class WpAppPasswordDeleteTool extends EngineTool
{
    public const string NAME = 'wp_app_password_delete';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/users/{user}/application-passwords/{uuid}';

    public const array PATH = [
        'user' => 'user',
        'uuid' => 'uuid',
    ];

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an application password for a WordPress user',
            'description' => 'Deletes an application password by UUID. Optional `path` selects the install. The password stops working at once and cannot be read back or restored; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'user' => [
                    'description' => 'WordPress user login or ID.',
                    'type' => 'string',
                ],
                'uuid' => [
                    'description' => 'Application password UUID.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'user',
                'uuid',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
