<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_build_cache_build`: the Engine's
 * `POST /system/build-caches`, on the panel's own server.
 */
final class SystemBuildCacheBuildTool extends AccountEngineTool
{
    public const string NAME = 'system_build_cache_build';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/build-caches';

    public const array BODY = [
        'repository' => 'repository',
        'branch' => 'branch',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Build a public repository\'s caches',
            'description' => 'Builds a public repository on this host the way a deploy would and publishes its BuildKit caches, queued as a task; later deploys of that repository and branch import them. Only a public https URL. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'repository' => [
                    'description' => 'A public https clone URL. Example: https://github.com/TwiN/gatus.',
                    'type' => 'string',
                ],
                'branch' => [
                    'description' => 'The branch projects deploy; the default branch when omitted. Example: master.',
                    'type' => 'string',
                ],
            ], [
                'repository',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
