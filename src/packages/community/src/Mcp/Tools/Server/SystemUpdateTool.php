<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_update`: the Engine's
 * `PUT /system/update`, on the panel's own server.
 */
final class SystemUpdateTool extends AccountEngineTool
{
    public const string NAME = 'system_update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/update';

    public const array BODY = [
        'license_key' => 'license_key',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update the engine to its newest release',
            'description' => 'Replaces the engine\'s code with the newest release and restarts the engine stack: API and MCP clients disconnect for about a minute, while hosted sites keep running. It runs in the background and answers at once; read how it ended from `latest_update` in GET /system/info. A release older than the running one is refused (`result: refused`); a newer commit of the running version is installed as an update within the release, and when the newest release is the running commit nothing changes (`result: up_to_date`). A run that fails after replacing the engine\'s files puts the previous release back (`result: rolled_back`); database migrations the new release ran stay.',
            'inputSchema' => self::input([
                'license_key' => [
                    'description' => 'Accepted for older callers; ignored',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
