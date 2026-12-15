<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `backup_item_download`: download a backup item, the Engine's
 * `GET /projects/{username}/backups/{id}/items/{item}/download`.
 */
final class BackupItemDownloadTool extends EngineTool
{
    public const string NAME = 'backup_item_download';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/backups/{id}/items/{item}/download';

    public const bool RETURNS_FILE = true;

    public const array PATH = [
        'id' => 'id',
        'item' => 'item',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Download a backup item',
            'description' => 'Streams the stored object. Local containers serve the file directly (Range supported); S3 and FTP stream through the Engine. Available for PHP hosting and DinD projects. Answers 409 `backup_not_completed` while the backup is not completed, 404 when the backup or item is not this project\'s.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'item' => [
                    'type' => 'integer',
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
                'id',
                'item',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
