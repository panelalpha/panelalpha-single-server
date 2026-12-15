<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_option_list`: list WordPress options, the Engine's
 * `GET /projects/{username}/wp/options`.
 */
final class WpOptionListTool extends EngineTool
{
    public const string NAME = 'wp_option_list';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/wp/options';

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List WordPress options',
            'description' => 'Lists options on the project\'s WordPress install. Optional `path` selects the install; omitted, the main domain document root is used.',
            'inputSchema' => self::input(WordPressInstall::properties(), []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
