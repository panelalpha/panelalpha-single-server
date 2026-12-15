<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_info`: the Engine's
 * `GET /system/info`, on the panel's own server.
 */
final class SystemInfoTool extends AccountEngineTool
{
    public const string NAME = 'system_info';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/info';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get system information',
            'description' => 'Get system information.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
