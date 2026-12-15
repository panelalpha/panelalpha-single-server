<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_maintenance_set`: a WordPress project's maintenance mode, which
 * shows visitors a notice, turned on or off.
 */
final class WpMaintenanceSetTool extends RouteTool
{
    public const string NAME = 'wp_maintenance_set';

    public const string ROUTE = 'client-area.projects.wordpress.maintenance.update';

    public const string TOOLSET = 'wp-maintenance';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn maintenance mode on or off',
            'description' => 'Turn a WordPress project\'s maintenance mode, which shows visitors a notice on or off.',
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
