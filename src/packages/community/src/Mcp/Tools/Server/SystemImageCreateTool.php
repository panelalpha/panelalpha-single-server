<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_create`: the Engine's
 * `POST /system/images`, on the panel's own server.
 */
final class SystemImageCreateTool extends AccountEngineTool
{
    public const string NAME = 'system_image_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/images';

    public const array BODY = [
        'ref' => 'ref',
        'source' => 'source',
        'dockerfile' => 'dockerfile',
        'build_args' => 'build_args',
        'why' => 'why',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an operator base image',
            'description' => 'Adds an operator base image to this host\'s cache registry (source pull, build from a Dockerfile with no context, or local), queued as a task. Every project on the host can then build FROM it; it is readable by all of them, so no secrets. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'ref' => [
                    'description' => 'The image name with a tag. Example: whmcs-dev-base:php8.3.',
                    'type' => 'string',
                ],
                'source' => [
                    'description' => 'One of: pull, build, local. Example: build.',
                    'type' => 'string',
                ],
                'dockerfile' => [
                    'description' => 'The Dockerfile text; build only.',
                    'type' => 'string',
                ],
                'build_args' => [
                    'description' => 'Build arguments; build only. They show in the image history.',
                    'type' => 'object',
                ],
                'why' => [
                    'description' => 'A note on what the image is for.',
                    'type' => 'string',
                ],
            ], [
                'ref',
                'source',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
