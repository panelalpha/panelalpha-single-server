<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_list`: a WordPress project's plugins.
 */
final class WpPluginListTool extends RouteTool
{
    public const string NAME = 'wp_plugin_list';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.index';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List plugins',
            'description' => 'List a WordPress project\'s plugins: each with its version, whether it is active and its update.',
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
