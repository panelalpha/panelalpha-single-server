<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_ssl_config_set`: the Engine's
 * `PUT /system/ssl-config`, on the panel's own server.
 */
final class SystemSslConfigSetTool extends AccountEngineTool
{
    public const string NAME = 'system_ssl_config_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/ssl-config';

    public const array BODY = [
        'issuer' => 'issuer',
        'sites_base_domain' => 'sites_base_domain',
        'acme_directory_url' => 'acme_directory_url',
        'acme_email' => 'acme_email',
        'shared_zone_issuance' => 'shared_zone_issuance',
        'auto_issuance' => 'auto_issuance',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set how certificates for project sites are obtained',
            'description' => 'Only the fields present are changed. `issuer` self_signed (the default) means the engine signs each project domain\'s certificate itself; acme means it obtains one from an authority over HTTP-01 as each domain is created, which needs the domain to resolve to this host. `sites_base_domain` is what a project without a domain of its own is named under: <project>.<that>.',
            'inputSchema' => self::input([
                'issuer' => [
                    'description' => 'One of: self_signed, acme.',
                    'type' => 'string',
                ],
                'sites_base_domain' => [
                    'description' => 'The domain new projects are named under. Empty clears it. A wildcard zone the fleet shares is accepted and reported as shared_zone: certificates there spend an allowance every engine on it draws on.',
                    'type' => 'string',
                ],
                'acme_directory_url' => [
                    'description' => 'Any RFC 8555 directory URL. \'staging\' and \'live\' are shorthands for Let\'s Encrypt\'s. Empty restores the default.',
                    'type' => 'string',
                ],
                'acme_email' => [
                    'description' => 'ACME account contact; empty clears it.',
                    'type' => 'string',
                ],
                'shared_zone_issuance' => [
                    'description' => 'Whether to obtain certificates for names on a wildcard zone the whole fleet shares (panelalpha.direct, nip.io, sslip.io). Off by default: those are one registered domain each for every engine, and Let\'s Encrypt counts 50 new certificates per registered domain per week across all of them. On, a project on the default name gets a real certificate like any other; off, it keeps the self-signed one and the reason is logged. Domains a customer owns are never affected either way.',
                    'type' => 'boolean',
                ],
                'auto_issuance' => [
                    'description' => 'Whether a project domain still on the engine\'s self-signed certificate is given a Let\'s Encrypt one once its DNS points here, checked every five minutes with a growing wait per name. On by default; the shared-zone rule above still applies.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
