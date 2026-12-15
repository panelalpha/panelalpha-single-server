<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_search`: plugins of WordPress.org that match a search.
 */
final class WpPluginSearchTool extends RouteTool
{
    public const string NAME = 'wp_plugin_search';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.search';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Search plugins',
            'description' => 'Search WordPress.org for plugins to install with wp_plugin_install.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'term' => ['type' => 'string', 'description' => 'Words to look for.'],
                ],
                'required' => ['name', 'term'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
