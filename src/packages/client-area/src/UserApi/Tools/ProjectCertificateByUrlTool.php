<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_cert_detect_by_url`: the certificate a project's address serves.
 */
final class ProjectCertificateByUrlTool extends RouteTool
{
    public const string NAME = 'ssl_cert_detect_by_url';

    public const string ROUTE = 'client-area.projects.ssl.detected_by_url';

    public const string TOOLSET = 'sslcertificates';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a project\'s certificate',
            'description' => 'Check the certificate a project\'s address really serves to visitors.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
