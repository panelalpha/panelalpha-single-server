<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_sites_db_get`: the Engine's
 * `GET /system/sites-db`, on the panel's own server.
 */
final class SystemSitesDbGetTool extends AccountEngineTool
{
    public const string NAME = 'system_sites_db_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/system/sites-db';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the site database\'s cache sizes',
            'description' => 'Reads the cache sizes of the shared MariaDB for hosted PHP sites, set and running. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
