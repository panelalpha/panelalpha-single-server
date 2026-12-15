<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `app_install`: install the app (e.g. run WordPress installer), the Engine's
 * `POST /projects/{username}/app/install`.
 */
final class AppInstallTool extends EngineTool
{
    public const string NAME = 'app_install';

    public const string TOOLSET = 'appusers';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/app/install';

    public const array BODY = [
        'url' => 'url',
        'title' => 'title',
        'admin_user' => 'admin_user',
        'admin_email' => 'admin_email',
        'admin_password' => 'admin_password',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install the app (e.g. run WordPress installer)',
            'description' => 'Install the app (e.g. run WordPress installer)',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'Example: https://example.com.',
                    'type' => 'string',
                ],
                'title' => [
                    'description' => 'Example: My Site.',
                    'type' => 'string',
                ],
                'admin_user' => [
                    'description' => 'Example: admin.',
                    'type' => 'string',
                ],
                'admin_email' => [
                    'description' => 'Example: admin@example.com.',
                    'type' => 'string',
                ],
                'admin_password' => [
                    'minLength' => 8,
                    'type' => 'string',
                ],
            ], [
                'url',
                'title',
                'admin_user',
                'admin_email',
                'admin_password',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
