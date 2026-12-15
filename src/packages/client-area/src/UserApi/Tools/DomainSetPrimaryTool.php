<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_set_primary`: one of a project's domains made its main domain, as
 * the Client Area's Domains page does.
 */
final class DomainSetPrimaryTool extends RouteTool
{
    public const string NAME = 'domain_set_primary';

    public const string ROUTE = 'client-area.hosting.domains.set_as_primary';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a domain the main one',
            'description' => 'Make one of a project\'s domains its main domain.',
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
