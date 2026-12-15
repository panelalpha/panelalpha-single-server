<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_reload`: the Engine's
 * `PUT /firewall/reload`, on the panel's own server.
 */
final class FirewallReloadTool extends AccountEngineTool
{
    public const string NAME = 'firewall_reload';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/reload';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Reload the firewall',
            'description' => 'Reload the firewall.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
