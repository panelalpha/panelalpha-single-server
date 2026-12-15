<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_domain_list`: the domains of the user's projects on one service.
 */
final class ServiceDomainListTool extends RouteTool
{
    public const string NAME = 'service_domain_list';

    public const string ROUTE = 'client-area.hosting.services.domains.index';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a service\'s domains',
            'description' => 'List the domains of your projects on a service.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'search_term' => ['type' => 'string', 'description' => 'Only domains with this text.'],
                ],
                'required' => ['service_id'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
