<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_api_access_deny`: the Engine's
 * `DELETE /system/api-access/{project}`, on the panel's own server.
 */
final class SystemApiAccessDenyTool extends AccountEngineTool
{
    public const string NAME = 'system_api_access_deny';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/api-access/{project}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Stop a project using the Engine API',
            'description' => 'Revokes every Engine API token a project was given and closes the host firewall to its containers. Refused 403 for a project-scoped token. The tokens it revokes are gone and a new allowance issues new ones; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'project' => [
                    'type' => 'string',
                ],
            ], [
                'project',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
