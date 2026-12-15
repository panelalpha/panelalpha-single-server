<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_remove`: the certificate installed for one of a project's
 * domains, removed as the Client Area's SSL page removes it.
 */
final class SslCertRemoveTool extends RouteTool
{
    public const string NAME = 'ssl_cert_remove';

    public const string ROUTE = 'client-area.hosting.ssl.remove';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array QUERY = ['domain'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a certificate',
            'description' => 'Remove the certificate installed for one of a project\'s domains; answers the certificate the domain carries after it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain, as domain_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
