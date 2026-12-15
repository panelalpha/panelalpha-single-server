<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_prewarm_get`: the Engine's
 * `GET /system/prewarm`, on the panel's own server.
 */
final class SystemPrewarmGetTool extends AccountEngineTool
{
    public const string NAME = 'system_prewarm_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/prewarm';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read which base images the host keeps ready',
            'description' => 'Reads which catalogue base images the host prewarms ahead of any deploy, the disk budget and reserve, and every image that could be selected. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
