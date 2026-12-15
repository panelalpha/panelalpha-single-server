<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_trusted_list`: the Engine's
 * `GET /firewall/trusted`, on the panel's own server.
 */
final class FirewallTrustedListTool extends AccountEngineTool
{
    public const string NAME = 'firewall_trusted_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/firewall/trusted';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List trusted addresses',
            'description' => 'Addresses the login protection (fail2ban) never bans: failed SSH, SFTP, FTP and engine API logins from them are not counted. They are not allow rules; the firewall rules still apply to them.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
