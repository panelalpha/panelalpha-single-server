<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cloudflare_tunnel_token_delete`: the project's Cloudflare API token, removed.
 */
final class CloudflareTunnelTokenDeleteTool extends RouteTool
{
    public const string NAME = 'cloudflare_tunnel_token_delete';

    public const string ROUTE = 'client-area.projects.cloudflare_tunnel.token.destroy';

    public const string TOOLSET = 'cloudflare-tunnel';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a project\'s Cloudflare API token',
            'description' => 'Remove the project\'s Cloudflare API token. It is refused while Cloudflare tunnels run on it unless `force` is true, which removes those tunnels first. Ask the user to confirm first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'force' => ['type' => 'boolean', 'description' => 'True to remove the project\'s Cloudflare tunnels with the token.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
