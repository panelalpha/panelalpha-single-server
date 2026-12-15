<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_settings_get`: whether one of a project's domains forces HTTPS.
 */
final class SslSettingsGetTool extends RouteTool
{
    public const string NAME = 'ssl_settings_get';

    public const string ROUTE = 'client-area.hosting.ssl.settings.show';

    public const string TOOLSET = 'sslcertificates';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a domain\'s HTTPS setting',
            'description' => 'Read whether one of a project\'s domains sends every HTTP visit to HTTPS.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
