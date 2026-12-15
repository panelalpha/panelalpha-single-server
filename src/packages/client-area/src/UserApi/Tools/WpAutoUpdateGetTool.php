<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_auto_update_get`: which WordPress updates a project takes on its
 * own.
 */
final class WpAutoUpdateGetTool extends RouteTool
{
    public const string NAME = 'wp_auto_update_get';

    public const string ROUTE = 'client-area.projects.wordpress.auto_update.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read automatic updates',
            'description' => 'Read which WordPress core, plugin and theme updates a project takes on its own.',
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
