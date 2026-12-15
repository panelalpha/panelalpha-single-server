<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_build_cache_list`: the Engine's
 * `GET /system/build-caches`, on the panel's own server.
 */
final class SystemBuildCacheListTool extends AccountEngineTool
{
    public const string NAME = 'system_build_cache_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/build-caches';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the build caches this host keeps for its projects',
            'description' => 'Lists the BuildKit caches this host keeps for public repositories: one per repository, branch and build. A deploy of that repository and branch imports its cache by itself. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
