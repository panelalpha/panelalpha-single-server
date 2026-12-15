<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_install`: a theme of WordPress.org installed on a
 * WordPress project.
 */
final class WpThemeInstallTool extends RouteTool
{
    public const string NAME = 'wp_theme_install';

    public const string ROUTE = 'client-area.projects.wordpress.themes.install';

    public const string TOOLSET = 'wp-themes';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['name' => 'slug'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install a theme',
            'description' => 'Install a theme of WordPress.org on a WordPress project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'slug' => ['type' => 'string', 'description' => 'The theme\'s slug on WordPress.org, as wp_theme_search answers it.'],
                    'force' => ['type' => 'boolean', 'description' => 'True to install over a copy that is already there.'],
                ],
                'required' => ['name', 'slug'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
