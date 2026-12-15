<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_ssl_config_get`: the Engine's
 * `GET /system/ssl-config`, on the panel's own server.
 */
final class SystemSslConfigGetTool extends AccountEngineTool
{
    public const string NAME = 'system_ssl_config_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/ssl-config';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get how certificates for project sites are obtained',
            'description' => 'How certificates for project sites are obtained.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
