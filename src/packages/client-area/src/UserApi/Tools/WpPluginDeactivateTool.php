<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_deactivate`: a plugin of a WordPress project turned off.
 */
final class WpPluginDeactivateTool extends RouteTool
{
    public const string NAME = 'wp_plugin_deactivate';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.deactivate';

    public const string TOOLSET = 'wp-plugins';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Deactivate a plugin',
            'description' => 'Turn off a plugin of a WordPress project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'plugin' => ['type' => 'string', 'description' => 'The plugin, as wp_plugin_list answers it (its directory, for example `akismet`).'],
                ],
                'required' => ['name', 'plugin'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
