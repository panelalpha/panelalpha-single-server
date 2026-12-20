<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_edge_cache_purge`: a WordPress project's Edge Cache emptied (a
 * project on a WP Cloud server; any other is refused).
 */
final class WpEdgeCachePurgeTool extends RouteTool
{
    public const string NAME = 'wp_edge_cache_purge';

    public const string ROUTE = 'client-area.projects.wordpress.edge_cache.purge';

    public const string TOOLSET = 'wp-edge-cache';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Purge the Edge Cache',
            'description' => 'Empty the Edge Cache of a WordPress project on a WP Cloud server.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
