<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_delete`: an addon domain or subdomain of a project, removed as the
 * Client Area's Domains page removes it.
 */
final class DomainDeleteTool extends RouteTool
{
    public const string NAME = 'domain_delete';

    public const string ROUTE = 'client-area.hosting.domains.destroy';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a domain',
            'description' => 'Remove an addon domain or a subdomain from a project. The main domain cannot be removed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
