<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cloudflare_tunnel_get`: a project's Cloudflare Tunnel: whether its API token is set, its tunnel hostnames and the domains one can be added to.
 */
final class CloudflareTunnelGetTool extends RouteTool
{
    public const string NAME = 'cloudflare_tunnel_get';

    public const string ROUTE = 'client-area.projects.cloudflare_tunnel.show';

    public const string TOOLSET = 'cloudflare-tunnel';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Show a project\'s Cloudflare Tunnel',
            'description' => 'Whether the project\'s Cloudflare API token is set (the token itself is never answered), the Cloudflare tunnel hostnames in front of its domains (`hostname`, `domain`, `url`, `dns_record`: whether the CNAME is in the zone, `created_at`) and the project\'s domains a hostname can be added to.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
