<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cloudflare_tunnel_token_set`: the project's Cloudflare API token, which its Cloudflare tunnels run on.
 */
final class CloudflareTunnelTokenSetTool extends RouteTool
{
    public const string NAME = 'cloudflare_tunnel_token_set';

    public const string ROUTE = 'client-area.projects.cloudflare_tunnel.token.update';

    public const string TOOLSET = 'cloudflare-tunnel';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a project\'s Cloudflare API token',
            'description' => 'Store the Cloudflare API token the project\'s Cloudflare tunnels run on. Cloudflare checks it first; the answer names its account and never the token. It needs the permissions Account · Cloudflare Tunnel · Edit, Zone · Zone · Read and Zone · DNS · Edit on the zones of the hostnames.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'token' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The Cloudflare API token.'],
                ],
                'required' => ['name', 'token'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
