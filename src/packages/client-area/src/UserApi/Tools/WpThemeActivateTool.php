<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_activate`: the theme a WordPress site shows.
 */
final class WpThemeActivateTool extends RouteTool
{
    public const string NAME = 'wp_theme_activate';

    public const string ROUTE = 'client-area.projects.wordpress.themes.activate';

    public const string TOOLSET = 'wp-themes';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array MULTI_SEGMENT = ['theme'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Activate a theme',
            'description' => 'Make a theme the one a WordPress site shows.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'theme' => ['type' => 'string', 'description' => 'The theme, as wp_theme_list answers it (its directory, for example `twentytwentyfour`).'],
                ],
                'required' => ['name', 'theme'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
