<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_enable`: the Engine's
 * `PUT /firewall/enable`, on the panel's own server.
 */
final class FirewallEnableTool extends AccountEngineTool
{
    public const string NAME = 'firewall_enable';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/enable';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Enable the firewall',
            'description' => 'Enable the firewall.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
