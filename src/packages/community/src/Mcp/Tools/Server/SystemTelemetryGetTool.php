<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_telemetry_get`: the Engine's
 * `GET /system/telemetry`, on the panel's own server.
 */
final class SystemTelemetryGetTool extends AccountEngineTool
{
    public const string NAME = 'system_telemetry_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/telemetry';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get what this engine reports about itself',
            'description' => 'Reads whether this engine sends failure reports, how much they carry, whether application source is uploaded with them, and whether bug reports may be filed. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
