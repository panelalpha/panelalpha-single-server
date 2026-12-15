<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_install`: a certificate of the user's own installed on one of a
 * project's domains.
 */
final class SslCertInstallTool extends RouteTool
{
    public const string NAME = 'ssl_cert_install';

    public const string ROUTE = 'client-area.hosting.ssl.install';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install a certificate',
            'description' => 'Install a certificate of your own on one of a project\'s domains: the certificate, its private key and the CA bundle, in PEM.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain, as domain_list answers it.'],
                    'certificate' => ['type' => 'string', 'description' => 'The certificate, in PEM.'],
                    'key' => ['type' => 'string', 'description' => 'Its private key, in PEM.'],
                    'cabundle' => ['type' => 'string', 'description' => 'The CA bundle, in PEM.'],
                ],
                'required' => ['name', 'domain', 'certificate', 'key'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
