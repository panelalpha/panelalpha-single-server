<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_prewarm_set`: the Engine's
 * `PUT /system/prewarm`, on the panel's own server.
 */
final class SystemPrewarmSetTool extends AccountEngineTool
{
    public const string NAME = 'system_prewarm_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/prewarm';

    public const array BODY = [
        'images' => 'images',
        'budget' => 'budget',
        'reserve' => 'reserve',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change which base images the host keeps ready',
            'description' => 'Sets which catalogue base images the host prewarms (images: the whole selection, ids from system_prewarm_get), the disk one prewarm may spend (budget, e.g. 6G or none) and the free disk it keeps (reserve, e.g. 10G); null puts .env-core back in charge. Applies at the next prewarm. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'images' => [
                    'description' => 'Every image to keep ready; [] for none, null for what .env-core says. Example: ["php:8.3","composer"].',
                    'type' => [
                        'array',
                        'null',
                    ],
                ],
                'budget' => [
                    'description' => 'A size like 6G or 512M, or none for anything down to the reserve; null for .env-core or the default. Example: 6G.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'reserve' => [
                    'description' => 'A size like 10G; null for .env-core or the default. Example: 10G.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
