<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_api_access_rotate`: the Engine's
 * `POST /system/api-access/{project}/rotate`, on the panel's own server.
 */
final class SystemApiAccessRotateTool extends AccountEngineTool
{
    public const string NAME = 'system_api_access_rotate';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/api-access/{project}/rotate';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Replace an allowed project\'s Engine API token',
            'description' => 'Replaces an allowed project\'s Engine API token without changing its scope, and answers the entry and the id of the apply task that delivers it. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'project' => [
                    'type' => 'string',
                ],
            ], [
                'project',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
