<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_egress_list`: the Engine's
 * `GET /system/egress`, on the panel's own server.
 */
final class SystemEgressListTool extends AccountEngineTool
{
    public const string NAME = 'system_egress_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/egress';

    public const array QUERY = [
        'days' => 'days',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List what the outbound limits stopped',
            'description' => 'Lists the projects and builds the server\'s default outbound limits stopped (a network-scan block, too many new connections, or direct SMTP), with the settings in force. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'days' => [
                    'description' => 'Every event of the last N days (1-90) instead of the ones in force.',
                    'minimum' => 1,
                    'maximum' => 90,
                    'type' => 'integer',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
