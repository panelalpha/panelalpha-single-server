<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_detect`: the certificate one of a project's domains really serves
 * to visitors.
 */
final class SslCertDetectTool extends RouteTool
{
    public const string NAME = 'ssl_cert_detect';

    public const string ROUTE = 'client-area.hosting.ssl.detected';

    public const string TOOLSET = 'sslcertificates';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a domain\'s certificate',
            'description' => 'Check the certificate one of a project\'s domains really serves to visitors, and whether the domain points at this server.',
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
