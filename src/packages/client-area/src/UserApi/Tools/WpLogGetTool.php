<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_log_get`: a WordPress project's debug log.
 */
final class WpLogGetTool extends RouteTool
{
    public const string NAME = 'wp_log_get';

    public const string ROUTE = 'client-area.projects.wordpress_logs.show';

    public const string TOOLSET = 'wp-logs';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the WordPress log',
            'description' => 'Read a WordPress project\'s debug log (wp-content/debug.log).',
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
