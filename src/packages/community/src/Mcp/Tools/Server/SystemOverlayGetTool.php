<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_overlay_get`: the Engine's
 * `GET /system/overlay`, on the panel's own server.
 */
final class SystemOverlayGetTool extends AccountEngineTool
{
    public const string NAME = 'system_overlay_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/overlay';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the global overlay',
            'description' => 'The HTML the host proxy writes into the HTML pages of every project that does not hide it, or null when there is none.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
