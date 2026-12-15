<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_core_check_update`: list available WordPress core updates, the Engine's
 * `GET /projects/{username}/wp/core/updates`.
 */
final class WpCoreCheckUpdateTool extends EngineTool
{
    public const string NAME = 'wp_core_check_update';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/core/updates';

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List available WordPress core updates',
            'description' => 'Lists core versions newer than the installed one (WP-CLI `core check-update`); an empty list when WordPress is up to date. Optional `path` selects the install; omitted, the main domain document root is used.',
            'inputSchema' => self::input(WordPressInstall::properties(), []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
