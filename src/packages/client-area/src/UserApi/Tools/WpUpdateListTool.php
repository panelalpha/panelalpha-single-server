<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_update_list`: the WordPress, plugin and theme updates a project
 * can take.
 */
final class WpUpdateListTool extends RouteTool
{
    public const string NAME = 'wp_update_list';

    public const string ROUTE = 'client-area.projects.wordpress.updates';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List WordPress updates',
            'description' => 'List the WordPress core, plugin and theme updates a project can take.',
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
