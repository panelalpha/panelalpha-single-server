<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `ssl_check`: check the certificate a domain really serves, the Engine's
 * `GET /projects/{username}/domains/{domain}/ssl-check`.
 */
final class SslCheckTool extends EngineTool
{
    public const string NAME = 'ssl_check';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/ssl-check';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check the certificate a domain really serves',
            'description' => 'Connects to the domain over TLS on its main HTTPS port (`https_port`, 443 unless the domain set others), with the domain as SNI, and reads the certificate it presents: once at the address its DNS gives (public, what a visitor gets) and once at the address this project\'s webserver listens on (engine, what this host serves). status is the public verdict: trusted, self_signed, untrusted_issuer, expired, not_yet_valid, domain_mismatch or unreadable, else not_resolving, refused_address or unreachable. engine.serves_installed is false when the webserver serves something other than the installed certificate, for example after a renewal it has not reloaded.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
