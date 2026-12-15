<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_core_status`: read WordPress core status, the Engine's
 * `GET /projects/{username}/wp/core`.
 */
final class WpCoreStatusTool extends EngineTool
{
    public const string NAME = 'wp_core_status';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/wp/core';

    public const array QUERY = WordPressInstall::ARGUMENTS;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read WordPress core status',
            'description' => 'Returns whether WordPress core is installed, which version the install reports, and `state`, which tells the reasons it is not installed apart: `installed`; `not_installed` (core, wp-config.php and the database are fine, the WordPress tables are missing); `no_config` (core files, no wp-config.php); `db_unreachable` (wp-config.php present, the database it names cannot be reached); `no_core` (no WordPress here, version is null); `no_db_client` (not installed or the database is unreachable, which the engine cannot tell apart without a MySQL client); `unknown` (not installed, for a reason the engine cannot tell). A site that fails to load (a fatal error) is a 422, not installed=false; pass skip_plugins to check past a broken plugin. Optional `path` selects the install; omitted, the main domain document root is used.',
            'inputSchema' => self::input(WordPressInstall::properties(), []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
