<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_domain_resolve`: whether a domain points at the user's server.
 */
final class ServiceDomainResolveTool extends RouteTool
{
    public const string NAME = 'service_domain_resolve';

    public const string ROUTE = 'client-area.hosting.services.domains.resolve';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check where a domain points',
            'description' => 'Check whether a domain already points at the server of your projects.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain' => ['type' => 'string', 'description' => 'The domain.'],
                ],
                'required' => ['service_id', 'domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
