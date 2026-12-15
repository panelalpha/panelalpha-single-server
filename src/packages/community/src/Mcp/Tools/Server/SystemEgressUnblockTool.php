<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_egress_unblock`: the Engine's
 * `DELETE /system/egress/{owner}`, on the panel's own server.
 */
final class SystemEgressUnblockTool extends AccountEngineTool
{
    public const string NAME = 'system_egress_unblock';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/egress/{owner}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Lift an outbound scan block',
            'description' => 'Lifts the outbound network-scan block of a project or build so it may open new connections again. Refused 403 for a project-scoped token. The block goes and its addresses start counting afresh, so a block has to be raised anew to stop them again; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'owner' => [
                    'description' => 'The project, or the build, as GET /system/egress names it.',
                    'type' => 'string',
                ],
            ], [
                'owner',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
