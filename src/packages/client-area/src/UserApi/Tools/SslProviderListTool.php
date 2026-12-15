<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_provider_list`: the certificate providers the user can order from.
 */
final class SslProviderListTool extends RouteTool
{
    public const string NAME = 'ssl_provider_list';

    public const string ROUTE = 'client-area.hosting.ssl_offer';

    public const string TOOLSET = 'sslcertificates';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List certificate providers',
            'description' => 'List the certificate providers you can order from (pass one\'s `id` to ssl_cert_request).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
