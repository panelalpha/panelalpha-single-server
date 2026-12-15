<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_request`: a certificate ordered for one of a project's domains,
 * as the Client Area's SSL page orders one.
 */
final class SslCertRequestTool extends RouteTool
{
    public const string NAME = 'ssl_cert_request';

    public const string ROUTE = 'client-area.hosting.ssl.order';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Order a certificate',
            'description' => 'Order a certificate for one of a project\'s domains (again, when an order failed). ssl_provider_list answers the providers; the default is used when none is passed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain, as domain_list answers it.'],
                    'provider_id' => ['type' => ['string', 'integer'], 'description' => 'The `id` of a provider, as ssl_provider_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
