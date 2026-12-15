<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_domain_check`: whether a domain can be a new project's on a
 * service.
 */
final class ServiceDomainCheckTool extends RouteTool
{
    public const string NAME = 'service_domain_check';

    public const string ROUTE = 'client-area.hosting.services.domains.validate';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a new domain',
            'description' => 'Check whether a domain can be a new project\'s on a service: free, valid and allowed by the plan.',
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
