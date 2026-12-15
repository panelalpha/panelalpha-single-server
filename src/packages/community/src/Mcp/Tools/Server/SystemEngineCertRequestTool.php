<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_engine_cert_request`: the Engine's
 * `PUT /system/engine-certificate`, on the panel's own server.
 */
final class SystemEngineCertRequestTool extends AccountEngineTool
{
    public const string NAME = 'system_engine_cert_request';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/engine-certificate';

    public const array BODY = [
        'domain' => 'domain',
        'email' => 'email',
        'ip' => 'ip',
        'staging' => 'staging',
        'force_renewal' => 'force_renewal',
        'skip_dns_check' => 'skip_dns_check',
        'dry_run' => 'dry_run',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Request the engine\'s own Let\'s Encrypt certificate',
            'description' => 'Obtains the certificate :2011 serves, for `domain` or the cert_domain setting. **This briefly takes every hosted site offline**: certbot needs the host\'s :80 and sites-http holds it, so the webserver is stopped for the length of the challenge and brought back after — usually seconds. It is not the mechanism project certificates use. Blocks until the request finishes, up to 15 minutes. Use dry_run first: it runs the full challenge against staging and writes nothing.',
            'inputSchema' => self::input([
                'domain' => [
                    'description' => 'The name to certify; default: the cert_domain setting.',
                    'type' => 'string',
                ],
                'email' => [
                    'description' => 'ACME account email; default: the cert_email setting.',
                    'type' => 'string',
                ],
                'ip' => [
                    'description' => 'The public address, when detection gets it wrong.',
                    'type' => 'string',
                ],
                'staging' => [
                    'description' => 'Let\'s Encrypt staging: untrusted, spends no rate limit.',
                    'type' => 'boolean',
                ],
                'force_renewal' => [
                    'type' => 'boolean',
                ],
                'skip_dns_check' => [
                    'description' => 'Do not verify the name resolves to this host first.',
                    'type' => 'boolean',
                ],
                'dry_run' => [
                    'description' => 'Full challenge, no certificate, nothing installed.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
