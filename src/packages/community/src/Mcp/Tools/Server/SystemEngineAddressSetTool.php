<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_engine_address_set`: the Engine's
 * `PUT /system/engine-address`, on the panel's own server.
 */
final class SystemEngineAddressSetTool extends AccountEngineTool
{
    public const string NAME = 'system_engine_address_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/engine-address';

    public const array BODY = [
        'cert_domain' => 'cert_domain',
        'cert_email' => 'cert_email',
        'default_tunnel' => 'default_tunnel',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the engine\'s certificate name or default tunnel',
            'description' => 'Changes the certificate name new project sites are named under (cert_domain; empty restores the default), the Let\'s Encrypt email, or the default tunnel for new projects (panelalpha or none). Nothing is issued: system_engine_cert_request does that. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'cert_domain' => [
                    'description' => 'A hostname that already points at this server; empty or null for the default. Example: panel.example.com.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'cert_email' => [
                    'description' => 'Where Let\'s Encrypt sends expiry warnings; empty or null for none. Example: ops@example.com.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'default_tunnel' => [
                    'description' => 'null removes the setting, which behaves as panelalpha. One of: panelalpha, none. Example: panelalpha.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
