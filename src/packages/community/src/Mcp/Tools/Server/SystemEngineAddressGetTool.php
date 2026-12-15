<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_engine_address_get`: the Engine's
 * `GET /system/engine-address`, on the panel's own server.
 */
final class SystemEngineAddressGetTool extends AccountEngineTool
{
    public const string NAME = 'system_engine_address_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/engine-address';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the engine\'s address and certificate name',
            'description' => 'Reads the address clients connect to this engine on, the name its certificate is issued for, the Let\'s Encrypt email, the default tunnel for new projects, and the certificate actually served. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
