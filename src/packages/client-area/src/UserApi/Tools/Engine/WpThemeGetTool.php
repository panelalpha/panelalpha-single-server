<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_theme_get`: read one installed WordPress theme, the Engine's
 * `GET /projects/{username}/wp/themes/{theme}`.
 */
final class WpThemeGetTool extends EngineTool
{
    public const string NAME = 'wp_theme_get';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/themes/{theme}';

    public const array PATH = [
        'theme' => 'theme',
    ];

    public const array QUERY = [
        ...WordPressInstall::ARGUMENTS,
        'fields' => 'fields',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read one installed WordPress theme',
            'description' => 'Returns one installed theme\'s details (WP-CLI `theme get`). A theme that is not installed is a 404. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'theme' => [
                    'description' => 'Theme slug.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
                'fields' => [
                    'description' => 'Comma-separated theme fields to return. Omitted: name, title, version, status, parent_theme, template_dir, stylesheet_dir, template, stylesheet, screenshot, description, author, tags, theme_root and theme_root_uri. Example: name,title,status,version.',
                    'type' => 'string',
                ],
            ], [
                'theme',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
