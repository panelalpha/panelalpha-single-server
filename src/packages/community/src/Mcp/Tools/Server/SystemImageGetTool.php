<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_get`: the Engine's
 * `GET /system/images/{id}`, on the panel's own server.
 */
final class SystemImageGetTool extends AccountEngineTool
{
    public const string NAME = 'system_image_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/images/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get one operator image',
            'description' => 'Gets one operator base image: its source, Dockerfile, last operation\'s state and error, and whether the cache registry holds it now. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
