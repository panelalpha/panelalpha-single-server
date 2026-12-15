<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_plugin_is_installed`: check whether a WordPress plugin is installed, the Engine's
 * `GET /projects/{username}/wp/plugins/{plugin}/installed`.
 */
final class WpPluginIsInstalledTool extends EngineTool
{
    public const string NAME = 'wp_plugin_is_installed';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/plugins/{plugin}/installed';

    public const array PATH = [
        'plugin' => 'plugin',
    ];

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check whether a WordPress plugin is installed',
            'description' => 'Answers installed true or false (WP-CLI `plugin is-installed`). A site that fails to load is a 422, not installed=false; pass skip_plugins to check past a broken plugin. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'plugin' => [
                    'description' => 'Plugin slug.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'plugin',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
