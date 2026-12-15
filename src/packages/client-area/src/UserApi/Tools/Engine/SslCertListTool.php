<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `ssl_cert_list`: list installed SSL certificates for the domains of a project, the Engine's
 * `GET /projects/{username}/domains/installed-ssl-certs`.
 */
final class SslCertListTool extends EngineTool
{
    public const string NAME = 'ssl_cert_list';

    public const string TOOLSET = 'sslcertificates';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/installed-ssl-certs';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List installed SSL certificates for the domains of a project',
            'description' => 'List installed SSL certificates for the domains of a project',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
