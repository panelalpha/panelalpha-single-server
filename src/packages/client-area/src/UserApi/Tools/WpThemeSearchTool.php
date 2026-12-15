<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_search`: themes of WordPress.org that match a search.
 */
final class WpThemeSearchTool extends RouteTool
{
    public const string NAME = 'wp_theme_search';

    public const string ROUTE = 'client-area.projects.wordpress.themes.search';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Search themes',
            'description' => 'Search WordPress.org for themes to install with wp_theme_install.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'term' => ['type' => 'string', 'description' => 'Words to look for.'],
                ],
                'required' => ['name', 'term'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
