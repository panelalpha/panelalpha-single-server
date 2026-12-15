<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_activate`: a plugin of a WordPress project turned on.
 */
final class WpPluginActivateTool extends RouteTool
{
    public const string NAME = 'wp_plugin_activate';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.activate';

    public const string TOOLSET = 'wp-plugins';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Activate a plugin',
            'description' => 'Turn on a plugin of a WordPress project.',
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
