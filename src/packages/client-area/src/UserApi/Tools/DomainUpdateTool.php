<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_update`: one of a project's domains, changed as the Client Area's
 * Domains page edits it.
 */
final class DomainUpdateTool extends RouteTool
{
    public const string NAME = 'domain_update';

    public const string ROUTE = 'client-area.hosting.domains.update';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a domain',
            'description' => 'Change one of a project\'s domains: its document root, its redirect, forced HTTPS or aliases. Only the fields passed change.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                    'document_root' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'The directory the domain serves, from the home directory, for example `/public_html/shop`.'],
                    'redirect_enabled' => ['type' => 'boolean', 'description' => 'True to redirect the domain to `redirect_url`.'],
                    'redirect_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'Where the domain redirects to, when `redirect_enabled` is true. An address without a scheme gets `https://`.'],
                    'force_https_redirect' => ['type' => 'boolean', 'description' => 'True to send every HTTP visit to HTTPS.'],
                    'aliases' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The names the domain also answers to; the list replaces the current one.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
