<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_auto_update_set`: which WordPress updates a project takes on its
 * own.
 */
final class WpAutoUpdateSetTool extends RouteTool
{
    public const string NAME = 'wp_auto_update_set';

    public const string ROUTE = 'client-area.projects.wordpress.auto_update.update';

    public const string TOOLSET = 'wp-auto-update';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set automatic updates',
            'description' => 'Set which WordPress updates a project takes on its own.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'auto_update' => ['type' => 'integer', 'enum' => [0, 1, 2], 'description' => 'Core updates: 0 none, 1 all versions (major ones included), 2 minor versions only.'],
                    'auto_update_plugins' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '1 to update plugins on their own.'],
                    'auto_update_themes' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '1 to update themes on their own.'],
                ],
                'required' => ['name', 'auto_update', 'auto_update_plugins', 'auto_update_themes'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
