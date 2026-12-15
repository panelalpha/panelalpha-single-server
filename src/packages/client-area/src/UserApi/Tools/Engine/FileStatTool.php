<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_stat`: get file or directory stats, the Engine's
 * `GET /projects/{username}/files/stat`.
 */
final class FileStatTool extends EngineTool
{
    public const string NAME = 'file_stat';

    public const string TOOLSET = 'files';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/files/stat';

    public const array QUERY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get file or directory stats',
            'description' => 'Get file or directory stats',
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
