<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_theme_is_installed`: check whether a WordPress theme is installed, the Engine's
 * `GET /projects/{username}/wp/themes/{theme}/installed`.
 */
final class WpThemeIsInstalledTool extends EngineTool
{
    public const string NAME = 'wp_theme_is_installed';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/themes/{theme}/installed';

    public const array PATH = [
        'theme' => 'theme',
    ];

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check whether a WordPress theme is installed',
            'description' => 'Answers installed true or false (WP-CLI `theme is-installed`). A site that fails to load is a 422, not installed=false; pass skip_plugins to check past a broken plugin. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'theme' => [
                    'description' => 'Theme slug.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'theme',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
