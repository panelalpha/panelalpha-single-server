<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `tunnel_list`: list a domain's public tunnel hostnames, the Engine's
 * `GET /projects/{username}/domains/{domain}/tunnels`.
 */
final class TunnelListTool extends EngineTool
{
    public const string NAME = 'tunnel_list';

    public const string TOOLSET = 'tunnels';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/tunnels';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a domain\'s public tunnel hostnames',
            'description' => 'Every tunnel the domain answers to. A tunnel whose engine lifetime (`valid_until`) has passed is omitted, whether or not the engine has removed it yet, so a client never serves an address past its lifetime. `valid_until` is the lifetime this engine was asked to enforce with `ttl_minutes`; it is null for a tunnel the engine does not expire, even one the proxy gave its own expiry in `details.valid_until`. `purpose` comes back top-level too.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
