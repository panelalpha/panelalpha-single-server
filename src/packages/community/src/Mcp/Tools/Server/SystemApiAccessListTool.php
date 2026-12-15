<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_api_access_list`: the Engine's
 * `GET /system/api-access`, on the panel's own server.
 */
final class SystemApiAccessListTool extends AccountEngineTool
{
    public const string NAME = 'system_api_access_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/system/api-access';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the projects allowed to use the Engine API',
            'description' => 'Lists the projects allowed to call this engine\'s API, with the scope of each token. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
