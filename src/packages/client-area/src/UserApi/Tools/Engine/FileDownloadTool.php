<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_download`: download a file, the Engine's
 * `GET /projects/{username}/files/download`.
 */
final class FileDownloadTool extends EngineTool
{
    public const string NAME = 'file_download';

    public const string TOOLSET = 'files';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/files/download';

    public const bool RETURNS_FILE = true;

    public const array QUERY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Download a file',
            'description' => 'Download a file',
            'inputSchema' => self::input([
                'path' => [
                    'type' => 'string',
                ],
                'offset' => [
                    'description' => 'Byte to start reading at. Default 0; pass the previous result\'s next_offset to continue.',
                    'minimum' => 0,
                    'type' => 'integer',
                ],
                'length' => [
                    'description' => 'Bytes to read, at most 49152 (the default). The result says whether there is `more`.',
                    'minimum' => 1,
                    'maximum' => 49152,
                    'type' => 'integer',
                ],
            ], [
                'path',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
