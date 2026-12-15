<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_sites_base_domain_set`: the domain new sites get a subdomain of,
 * changed.
 */
final class ServerSitesBaseDomainSetTool extends RouteTool
{
    public const string NAME = 'server_sites_base_domain_set';

    public const string ROUTE = 'community.settings.sites_base_domain.update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the sites\' base domain',
            'description' => 'Change the domain new sites get a subdomain of; empty or null for none.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'sites_base_domain' => ['type' => ['string', 'null'], 'maxLength' => 253, 'description' => 'The domain, or null for none.'],
                ],
                'required' => ['sites_base_domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
