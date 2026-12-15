<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_plugin_get`: read one installed WordPress plugin, the Engine's
 * `GET /projects/{username}/wp/plugins/{plugin}`.
 */
final class WpPluginGetTool extends EngineTool
{
    public const string NAME = 'wp_plugin_get';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/plugins/{plugin}';

    public const array PATH = [
        'plugin' => 'plugin',
    ];

    public const array QUERY = [
        ...WordPressInstall::ARGUMENTS,
        'fields' => 'fields',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read one installed WordPress plugin',
            'description' => 'Returns one installed plugin\'s details (WP-CLI `plugin get`). A plugin that is not installed is a 404. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'plugin' => [
                    'description' => 'Plugin slug.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
                'fields' => [
                    'description' => 'Comma-separated plugin fields to return. Omitted: name, title, author, version, description and status. Example: name,title,status,version.',
                    'type' => 'string',
                ],
            ], [
                'plugin',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
