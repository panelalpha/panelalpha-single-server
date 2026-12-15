<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_trusted_add`: the Engine's
 * `POST /firewall/trusted`, on the panel's own server.
 */
final class FirewallTrustedAddTool extends AccountEngineTool
{
    public const string NAME = 'firewall_trusted_add';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/trusted';

    public const array BODY = [
        'address' => 'address',
        'comment' => 'comment',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Trust an address',
            'description' => 'It is never banned again, and a ban it has now is lifted. Trust your own office, monitoring, or the panel that calls this engine, so a mistyped password or a stale token cannot lock it out.',
            'inputSchema' => self::input([
                'address' => [
                    'description' => 'IPv4/IPv6 address or CIDR, no wider than /8 (IPv4) or /16 (IPv6). Example: 203.0.113.7.',
                    'type' => 'string',
                ],
                'comment' => [
                    'description' => 'Why it is trusted. Trusting an address again without one keeps the comment it has. Example: office.',
                    'type' => 'string',
                ],
            ], [
                'address',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
