<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_move_contents`: move the immediate children of a directory, the Engine's
 * `POST /projects/{username}/files/move-contents`.
 */
final class FileMoveContentsTool extends EngineTool
{
    public const string NAME = 'file_move_contents';

    public const string TOOLSET = 'files';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/move-contents';

    public const array BODY = [
        'source_path' => 'source_path',
        'dest_path' => 'dest_path',
        'override' => 'override',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Move the immediate children of a directory',
            'description' => 'Move the immediate children of a directory',
            'inputSchema' => self::input([
                'source_path' => [
                    'description' => 'Example: /example.com/public_html/incoming.',
                    'type' => 'string',
                ],
                'dest_path' => [
                    'description' => 'Example: /example.com/public_html.',
                    'type' => 'string',
                ],
                'override' => [
                    'type' => 'boolean',
                ],
            ], [
                'source_path',
                'dest_path',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
