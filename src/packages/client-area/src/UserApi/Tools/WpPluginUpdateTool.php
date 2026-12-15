<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_update`: a plugin of a WordPress project updated.
 */
final class WpPluginUpdateTool extends RouteTool
{
    public const string NAME = 'wp_plugin_update';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.update';

    public const string TOOLSET = 'wp-plugins';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update a plugin',
            'description' => 'Update a plugin of a WordPress project to its newest version.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'plugin' => ['type' => 'string', 'description' => 'The plugin, as wp_plugin_list answers it (its directory, for example `akismet`).'],
                ],
                'required' => ['name', 'plugin'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
