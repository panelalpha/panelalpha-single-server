<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_delete`: a plugin deleted from a WordPress project.
 */
final class WpPluginDeleteTool extends RouteTool
{
    public const string NAME = 'wp_plugin_delete';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.destroy';

    public const string TOOLSET = 'wp-plugins';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a plugin',
            'description' => 'Delete a plugin from a WordPress project.',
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
