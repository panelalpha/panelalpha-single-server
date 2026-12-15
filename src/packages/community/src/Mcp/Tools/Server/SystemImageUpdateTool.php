<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_update`: the Engine's
 * `PUT /system/images/{id}`, on the panel's own server.
 */
final class SystemImageUpdateTool extends AccountEngineTool
{
    public const string NAME = 'system_image_update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/images/{id}';

    public const array BODY = [
        'dockerfile' => 'dockerfile',
        'build_args' => 'build_args',
        'why' => 'why',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change an operator base image',
            'description' => 'Changes an operator base image\'s note, or a build image\'s Dockerfile and build arguments; a changed build is rebuilt and re-published as a task. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'dockerfile' => [
                    'description' => 'The new Dockerfile text; build only.',
                    'type' => 'string',
                ],
                'build_args' => [
                    'description' => 'The new build arguments, replacing the old; build only.',
                    'type' => 'object',
                ],
                'why' => [
                    'type' => 'string',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
