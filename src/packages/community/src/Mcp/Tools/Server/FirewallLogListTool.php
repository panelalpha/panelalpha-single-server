<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_log_list`: the Engine's
 * `GET /firewall/logs`, on the panel's own server.
 */
final class FirewallLogListTool extends AccountEngineTool
{
    public const string NAME = 'firewall_log_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/firewall/logs';

    public const array QUERY = [
        'limit' => 'limit',
        'type' => 'type',
        'address' => 'address',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read what the firewall blocked and banned',
            'description' => 'Newest first. blocked: a connection refused by the default policy (on a published port too), as the kernel logged it, rate-limited. ban/unban: fail2ban banning or releasing an address. A connection dropped by an explicit deny rule is not logged.',
            'inputSchema' => self::input([
                'limit' => [
                    'minimum' => 1,
                    'maximum' => 1000,
                    'type' => 'integer',
                ],
                'type' => [
                    'description' => 'One of: blocked, ban, unban.',
                    'type' => 'string',
                ],
                'address' => [
                    'description' => 'Only entries for this IPv4 or IPv6 address.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
