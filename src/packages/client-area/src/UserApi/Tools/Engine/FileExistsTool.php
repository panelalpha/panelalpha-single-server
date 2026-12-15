<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_exists`: check if a file or directory exists, the Engine's
 * `GET /projects/{username}/files/exists`.
 */
final class FileExistsTool extends EngineTool
{
    public const string NAME = 'file_exists';

    public const string TOOLSET = 'files';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/files/exists';

    public const array QUERY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check if a file or directory exists',
            'description' => 'Check if a file or directory exists',
            'inputSchema' => self::input([
                'path' => [
                    'type' => 'string',
                ],
            ], [
                'path',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
