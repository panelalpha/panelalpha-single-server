<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_featured`: the featured themes of WordPress.org.
 */
final class WpThemeFeaturedTool extends RouteTool
{
    public const string NAME = 'wp_theme_featured';

    public const string ROUTE = 'client-area.projects.wordpress.themes.featured';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List featured themes',
            'description' => 'List the themes WordPress.org features, to install with wp_theme_install.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
