<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_overlay_delete`: the Engine's
 * `DELETE /system/overlay`, on the panel's own server.
 */
final class SystemOverlayDeleteTool extends AccountEngineTool
{
    public const string NAME = 'system_overlay_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/overlay';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove the global overlay',
            'description' => 'Stops writing the global overlay into pages. Projects\' own overlays stay. The global overlay text goes and is not kept, so it has to be written again; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
