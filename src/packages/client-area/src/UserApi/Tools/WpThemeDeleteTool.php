<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_delete`: a theme deleted from a WordPress project.
 */
final class WpThemeDeleteTool extends RouteTool
{
    public const string NAME = 'wp_theme_delete';

    public const string ROUTE = 'client-area.projects.wordpress.themes.destroy';

    public const string TOOLSET = 'wp-themes';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const array MULTI_SEGMENT = ['theme'];

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a theme',
            'description' => 'Delete a theme from a WordPress project.',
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
