<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_plugin_install`: a plugin of WordPress.org installed on a
 * WordPress project.
 */
final class WpPluginInstallTool extends RouteTool
{
    public const string NAME = 'wp_plugin_install';

    public const string ROUTE = 'client-area.projects.wordpress.plugins.install';

    public const string TOOLSET = 'wp-plugins';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['name' => 'slug'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install a plugin',
            'description' => 'Install a plugin of WordPress.org on a WordPress project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'slug' => ['type' => 'string', 'description' => 'The plugin\'s slug on WordPress.org, as wp_plugin_search answers it.'],
                    'force' => ['type' => 'boolean', 'description' => 'True to install over a copy that is already there.'],
                ],
                'required' => ['name', 'slug'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
