<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_chmod`: set the mode of a file or directory, the Engine's
 * `PUT /projects/{username}/files/chmod`.
 */
final class FileChmodTool extends EngineTool
{
    public const string NAME = 'file_chmod';

    public const string TOOLSET = 'files';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/chmod';

    public const array BODY = [
        'path' => 'path',
        'mode' => 'mode',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the mode of a file or directory',
            'description' => 'Set the mode of a file or directory',
            'inputSchema' => self::input([
                'path' => [
                    'description' => 'Example: /example.com/public_html/script.sh.',
                    'type' => 'string',
                ],
                'mode' => [
                    'description' => 'Example: 755.',
                    'type' => 'string',
                ],
            ], [
                'path',
                'mode',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
