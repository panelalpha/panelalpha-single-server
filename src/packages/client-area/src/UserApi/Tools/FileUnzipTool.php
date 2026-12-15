<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_unzip`: a zip archive of a project unpacked.
 */
final class FileUnzipTool extends FileManagerTool
{
    public const string NAME = 'file_unzip';

    public const string ROUTE = 'client-area.file_manager.unzip';

    public const string METHOD = 'POST';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Unzip an archive',
            'description' => 'Unpack a zip archive of a project, next to it or into a directory of its own.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The archive, from the project\'s home directory.'),
                    'folder' => ['type' => 'string', 'description' => 'A directory to unpack it into; leave it out to unpack next to the archive.'],
                ],
                'required' => ['name', 'path'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
