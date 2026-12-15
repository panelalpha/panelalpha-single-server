<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_featured`: the featured plugins of WordPress.org.
 */
final class WpPluginFeaturedTool extends RouteTool
{
    public const string NAME = 'wp_plugin_featured';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.featured';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List featured plugins',
            'description' => 'List the plugins WordPress.org features, to install with wp_plugin_install.',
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
