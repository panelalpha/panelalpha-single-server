<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_cache_flush`: a WordPress project's cache cleared.
 */
final class WpCacheFlushTool extends RouteTool
{
    public const string NAME = 'wp_cache_flush';

    public const string ROUTE = 'client-area.projects.wordpress.clear_cache';

    public const string TOOLSET = 'wp-cache';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Clear the WordPress cache',
            'description' => 'Clear a WordPress project\'s cache.',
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
