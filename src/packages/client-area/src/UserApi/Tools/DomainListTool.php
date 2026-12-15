<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_list`: a project's domains, as the Client Area's Domains page lists
 * them.
 */
final class DomainListTool extends RouteTool
{
    public const string NAME = 'domain_list';

    public const string ROUTE = 'client-area.hosting.domains.index';

    public const string TOOLSET = 'domains';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s domains',
            'description' => 'List a project\'s domains: the main domain, addon and subdomains, each with its document root, aliases, redirect and SSL state.',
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
