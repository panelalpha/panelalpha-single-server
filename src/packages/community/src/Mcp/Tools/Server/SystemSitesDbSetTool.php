<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_sites_db_set`: the Engine's
 * `PUT /system/sites-db`, on the panel's own server.
 */
final class SystemSitesDbSetTool extends AccountEngineTool
{
    public const string NAME = 'system_sites_db_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/sites-db';

    public const array BODY = [
        'innodb_buffer_pool_size' => 'innodb_buffer_pool_size',
        'key_buffer_size' => 'key_buffer_size',
        'aria_pagecache_buffer_size' => 'aria_pagecache_buffer_size',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the site database\'s cache sizes',
            'description' => 'Sets the cache sizes of the shared MariaDB for hosted PHP sites (e.g. 64M) and restarts it: every hosted PHP site loses its database for a few seconds, so ask the operator first. null restores a default. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'innodb_buffer_pool_size' => [
                    'description' => 'At least 8M; default 32M. null restores the default. Example: 64M.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'key_buffer_size' => [
                    'description' => 'At least 1M; default 8M. null restores the default. Example: 8M.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'aria_pagecache_buffer_size' => [
                    'description' => 'At least 1M; default 8M. null restores the default. Example: 8M.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
