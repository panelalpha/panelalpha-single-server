<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cloudflare_tunnel_delete`: a Cloudflare tunnel hostname of the project, removed.
 */
final class CloudflareTunnelDeleteTool extends RouteTool
{
    public const string NAME = 'cloudflare_tunnel_delete';

    public const string ROUTE = 'client-area.projects.cloudflare_tunnel.destroy';

    public const string TOOLSET = 'cloudflare-tunnel';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a Cloudflare tunnel hostname',
            'description' => 'Remove one of the project\'s Cloudflare tunnel hostnames and its CNAME.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'hostname' => ['type' => 'string', 'description' => 'The hostname, as cloudflare_tunnel_get lists it.'],
                ],
                'required' => ['name', 'hostname'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
