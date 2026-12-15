<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_maintenance_get`: a WordPress project's maintenance mode, which
 * shows visitors a notice.
 */
final class WpMaintenanceGetTool extends RouteTool
{
    public const string NAME = 'wp_maintenance_get';

    public const string ROUTE = 'client-area.projects.wordpress.maintenance.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read maintenance mode',
            'description' => 'Read a WordPress project\'s maintenance mode, which shows visitors a notice.',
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
