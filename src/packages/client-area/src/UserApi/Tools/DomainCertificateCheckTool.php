<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_certificate_check`: the certificate one of the user's domains
 * serves.
 */
final class DomainCertificateCheckTool extends RouteTool
{
    public const string NAME = 'domain_certificate_check';

    public const string ROUTE = 'client-area.projects.onboarding.ssl_certificate';

    public const string TOOLSET = 'projects';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a domain\'s certificate',
            'description' => 'Check the certificate one of your projects\' domains serves to visitors.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'domain' => ['type' => 'string', 'description' => 'The domain.'],
                ],
                'required' => ['domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
