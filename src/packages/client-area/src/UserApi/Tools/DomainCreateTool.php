<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_create`: an addon domain or a subdomain on a project, as the Client
 * Area's Domains page adds one.
 */
final class DomainCreateTool extends RouteTool
{
    public const string NAME = 'domain_create';

    public const string ROUTE = 'client-area.hosting.domains.store';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a domain',
            'description' => 'Add an addon domain or a subdomain to a project. A certificate is ordered for it unless `no_ssl` is true.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain to add, for example `shop.example.com`.'],
                    'type' => ['type' => 'string', 'enum' => ['addon', 'sub'], 'description' => '`addon` for a domain of its own, `sub` for a subdomain of `parent_domain`.'],
                    'parent_domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'For a subdomain: the project domain it is under.'],
                    'no_ssl' => ['type' => 'boolean', 'description' => 'True to add it without ordering a certificate.'],
                    'aliases' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Other names the domain also answers to.'],
                ],
                'required' => ['name', 'domain', 'type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
