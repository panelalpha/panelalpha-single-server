<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_update`: a theme of a WordPress project updated.
 */
final class WpThemeUpdateTool extends RouteTool
{
    public const string NAME = 'wp_theme_update';

    public const string ROUTE = 'client-area.projects.wordpress.themes.update';

    public const string TOOLSET = 'wp-themes';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array MULTI_SEGMENT = ['theme'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update a theme',
            'description' => 'Update a theme of a WordPress project to its newest version.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'theme' => ['type' => 'string', 'description' => 'The theme, as wp_theme_list answers it (its directory, for example `twentytwentyfour`).'],
                ],
                'required' => ['name', 'theme'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
