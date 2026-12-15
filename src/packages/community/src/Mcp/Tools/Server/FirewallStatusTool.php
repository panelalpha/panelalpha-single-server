<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_status`: the Engine's
 * `GET /firewall/status`, on the panel's own server.
 */
final class FirewallStatusTool extends AccountEngineTool
{
    public const string NAME = 'firewall_status';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/firewall/status';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the firewall status',
            'description' => 'Get the firewall status.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
