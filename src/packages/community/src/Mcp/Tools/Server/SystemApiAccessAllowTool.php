<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_api_access_allow`: the Engine's
 * `PUT /system/api-access/{project}`, on the panel's own server.
 */
final class SystemApiAccessAllowTool extends AccountEngineTool
{
    public const string NAME = 'system_api_access_allow';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/api-access/{project}';

    public const array BODY = [
        'scope' => 'scope',
        'mcp' => 'mcp',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Allow a project to use the Engine API, or change its scope',
            'description' => 'Allows a project to call this engine\'s API and opens the host firewall to the project\'s containers, minting a token for the given scope: self, a list of existing projects, or all (full privileges: an unscoped, operator-equivalent token). Allowing a project that already carries that scope changes nothing. A classic (PHP hosting) project is refused. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'project' => [
                    'type' => 'string',
                ],
                'scope' => [
                    'description' => 'What the token may act on. `self`, a list of existing project usernames, or `all`: full privileges, an unscoped token with the operator\'s reach. Example: all.',
                    'type' => 'string',
                ],
                'mcp' => [
                    'description' => 'Whether the token may also call MCP tools.',
                    'type' => 'boolean',
                ],
            ], [
                'project',
                'scope',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
