<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_theme_list`: a WordPress project's themes.
 */
final class WpThemeListTool extends RouteTool
{
    public const string NAME = 'wp_theme_list';

    public const string ROUTE = 'client-area.projects.wordpress.themes.index';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List themes',
            'description' => 'List a WordPress project\'s themes: each with its version, whether it is active and its update.',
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
