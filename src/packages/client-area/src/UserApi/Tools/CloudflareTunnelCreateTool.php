<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cloudflare_tunnel_create`: a Cloudflare tunnel hostname put in front of one of the project's domains.
 */
final class CloudflareTunnelCreateTool extends RouteTool
{
    public const string NAME = 'cloudflare_tunnel_create';

    public const string ROUTE = 'client-area.projects.cloudflare_tunnel.store';

    public const string TOOLSET = 'cloudflare-tunnel';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a Cloudflare tunnel hostname',
            'description' => 'Put a public hostname in a Cloudflare zone the project\'s token controls in front of one of the project\'s domains: the Engine adds the CNAME and routes it through its Cloudflare tunnel, with no DNS record or open port pointing at the server. Set the token first with cloudflare_tunnel_token_set.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The project domain the hostname reaches, as cloudflare_tunnel_get lists it.'],
                    'hostname' => ['type' => 'string', 'description' => 'The public hostname, in a zone of the token\'s account, for example `shop.example.com`.'],
                ],
                'required' => ['name', 'domain', 'hostname'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
