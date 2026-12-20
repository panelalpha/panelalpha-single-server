<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_edge_cache_defensive_mode_set`: the Edge Cache's defensive mode of a
 * WordPress project turned on for a time, or off (a project on a WP Cloud
 * server; any other is refused).
 */
final class WpEdgeCacheDefensiveModeSetTool extends RouteTool
{
    public const string NAME = 'wp_edge_cache_defensive_mode_set';

    public const string ROUTE = 'client-area.projects.wordpress.edge_cache.defensive_mode';

    public const string TOOLSET = 'wp-edge-cache';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn Edge Cache defensive mode on or off',
            'description' => 'Turn the Edge Cache defensive mode of a WordPress project on a WP Cloud server on for a number of seconds, or off.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'status' => ['type' => 'boolean', 'description' => 'True to turn it on, false to turn it off.'],
                    'ttl' => ['type' => 'integer', 'minimum' => 1, 'description' => 'How many seconds it stays on; needed to turn it on.'],
                ],
                'required' => ['name', 'status'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
