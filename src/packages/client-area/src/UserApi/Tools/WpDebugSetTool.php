<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_debug_set`: a WordPress project's debug mode (WP_DEBUG), turned
 * on or off.
 */
final class WpDebugSetTool extends RouteTool
{
    public const string NAME = 'wp_debug_set';

    public const string ROUTE = 'client-area.projects.wordpress.debug.update';

    public const string TOOLSET = 'wp-debug';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn debug mode on or off',
            'description' => 'Turn a WordPress project\'s debug mode (WP_DEBUG) on or off. On, errors are kept off the pages and logged to wp-content/debug.log.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'status' => ['type' => 'boolean', 'description' => 'True to turn it on, false to turn it off.'],
                ],
                'required' => ['name', 'status'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
