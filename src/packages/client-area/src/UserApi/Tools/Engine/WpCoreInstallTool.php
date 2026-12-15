<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_core_install`: install WordPress core, the Engine's
 * `POST /projects/{username}/wp/core/install`.
 */
final class WpCoreInstallTool extends EngineTool
{
    public const string NAME = 'wp_core_install';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/core/install';

    public const array BODY = [
        'url' => 'url',
        'title' => 'title',
        'admin_user' => 'admin_user',
        'admin_email' => 'admin_email',
        'admin_password' => 'admin_password',
        'skip_email' => 'skip_email',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install WordPress core',
            'description' => 'Runs `wp core install` with the site URL, title, admin user, admin email, and admin password. Optional `path` selects the document root to install into.',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'Example: https://example.test.',
                    'type' => 'string',
                ],
                'title' => [
                    'description' => 'Example: Example Site.',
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
                'skip_email' => [
                    'description' => 'Do not email the admin about the new site. Omitted: false.',
                    'type' => 'boolean',
                ],
                ...WordPressInstall::properties(),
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
