<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_domain_verify`: whether a domain of the user's own needs verifying
 * before it moves here.
 */
final class ServiceDomainVerifyTool extends RouteTool
{
    public const string NAME = 'service_domain_verify';

    public const string ROUTE = 'client-area.hosting.services.domains.verify';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a domain transfer',
            'description' => 'Check whether a domain of your own can be brought to a service and whether it needs verifying.',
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
