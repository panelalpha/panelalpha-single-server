<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_list`: the Engine's
 * `GET /system/images`, on the panel's own server.
 */
final class SystemImageListTool extends AccountEngineTool
{
    public const string NAME = 'system_image_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/images';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the base images this host keeps for its projects',
            'description' => 'Lists the base images this host keeps in its cache registry: the operator\'s own and the engine\'s catalogue, each with whether the registry holds it now and its digest. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
