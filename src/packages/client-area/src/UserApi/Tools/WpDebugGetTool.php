<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_debug_get`: a WordPress project's debug mode (WP_DEBUG).
 */
final class WpDebugGetTool extends RouteTool
{
    public const string NAME = 'wp_debug_get';

    public const string ROUTE = 'client-area.projects.wordpress.debug.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read debug mode',
            'description' => 'Read a WordPress project\'s debug mode (WP_DEBUG).',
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
