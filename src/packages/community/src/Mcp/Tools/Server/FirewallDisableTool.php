<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_disable`: the Engine's
 * `PUT /firewall/disable`, on the panel's own server.
 */
final class FirewallDisableTool extends AccountEngineTool
{
    public const string NAME = 'firewall_disable';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/disable';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Disable the firewall',
            'description' => 'Every port on the host is then open. The engine\'s own isolation of accounts and builds stays in force.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
