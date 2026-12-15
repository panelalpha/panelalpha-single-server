<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_sites_base_domain_get`: the domain new sites get a subdomain of.
 */
final class ServerSitesBaseDomainGetTool extends RouteTool
{
    public const string NAME = 'server_sites_base_domain_get';

    public const string ROUTE = 'community.settings.sites_base_domain.show';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the sites\' base domain',
            'description' => 'Read the domain new sites get a subdomain of, and the bases the server offers.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
