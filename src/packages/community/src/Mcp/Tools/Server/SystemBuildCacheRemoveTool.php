<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_build_cache_remove`: the Engine's
 * `DELETE /system/build-caches`, on the panel's own server.
 */
final class SystemBuildCacheRemoveTool extends AccountEngineTool
{
    public const string NAME = 'system_build_cache_remove';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/build-caches';

    public const array QUERY = [
        'repository' => 'repository',
        'branch' => 'branch',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a repository\'s build caches',
            'description' => 'Removes a repository\'s BuildKit caches from this host\'s cache registry, of one branch or all. Refused 403 for a project-scoped token. The cached layers go and the next build compiles them again; caches are not kept. This cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'repository' => [
                    'description' => 'The clone URL the caches were built from.',
                    'type' => 'string',
                ],
                'branch' => [
                    'description' => 'Only this branch; every branch when omitted.',
                    'type' => 'string',
                ],
            ], [
                'repository',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
