<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `file_zip`: files and directories of a project packed into a zip archive.
 */
final class FileZipTool extends FileManagerTool
{
    public const string NAME = 'file_zip';

    public const string ROUTE = 'client-area.file_manager.zip';

    public const string METHOD = 'POST';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Zip files',
            'description' => 'Pack files and directories of a project into a zip archive in a directory.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory to make the archive in.'),
                    'archive' => ['type' => 'string', 'description' => 'The archive\'s name, for example `site.zip`.'],
                    'directories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Directories, from the project\'s home directory (not from `path`), for example `project/assets`.'],
                    'files' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Files, from the project\'s home directory (not from `path`), for example `project/README.md`.'],
                ],
                'required' => ['name', 'archive'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    public static function routeBody(): array
    {
        $paths = ['type' => 'array', 'items' => ['type' => 'string']];

        return ['content' => 'application/json', 'properties' => [
            'disk' => self::disk(),
            'path' => self::path('The directory to make the archive in.'),
            'name' => ['type' => 'string', 'description' => 'The archive\'s name.'],
            'elements' => ['type' => 'object', 'properties' => ['directories' => $paths, 'files' => $paths]],
        ], 'required' => ['name', 'elements']];
    }

    protected static function input(array $fields): array
    {
        return [
            'path' => $fields['path'] ?? '',
            'name' => $fields['archive'] ?? '',
            'elements' => ['directories' => Payload::strings($fields['directories'] ?? null), 'files' => Payload::strings($fields['files'] ?? null)],
        ];
    }
}
