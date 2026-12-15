<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_get`: the certificate installed on the server for one of a
 * project's domains.
 */
final class SslCertGetTool extends RouteTool
{
    public const string NAME = 'ssl_cert_get';

    public const string ROUTE = 'client-area.hosting.ssl.installed';

    public const string TOOLSET = 'sslcertificates';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a domain\'s installed certificate',
            'description' => 'Read the certificate installed on the server for one of a project\'s domains: issuer, names and expiry.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain, as domain_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
