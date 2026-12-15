<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ssl_settings_set`: forced HTTPS on one of a project's domains, set as the
 * Client Area's SSL page sets it.
 */
final class SslSettingsSetTool extends RouteTool
{
    public const string NAME = 'ssl_settings_set';

    public const string ROUTE = 'client-area.hosting.ssl.settings.update';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Force HTTPS on a domain',
            'description' => 'Turn on or off sending every HTTP visit of one of a project\'s domains to HTTPS.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                    'force_https_redirect' => ['type' => 'boolean', 'description' => 'True to force HTTPS, false to stop.'],
                ],
                'required' => ['name', 'domain', 'force_https_redirect'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
