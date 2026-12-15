<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_mode_get`: the Engine's
 * `GET /modsec/mode`, on the panel's own server.
 */
final class ModsecModeGetTool extends AccountEngineTool
{
    public const string NAME = 'modsec_mode_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/mode';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get ModSecurity mode',
            'description' => 'Get ModSecurity mode.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
