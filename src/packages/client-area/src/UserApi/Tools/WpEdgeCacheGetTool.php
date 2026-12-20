<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_edge_cache_get`: a WordPress project's Edge Cache and defensive mode
 * (a project on a WP Cloud server; any other is refused).
 */
final class WpEdgeCacheGetTool extends RouteTool
{
    public const string NAME = 'wp_edge_cache_get';

    public const string ROUTE = 'client-area.projects.wordpress.edge_cache.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the Edge Cache',
            'description' => 'Read whether the Edge Cache and its defensive mode are on for a WordPress project on a WP Cloud server.',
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
