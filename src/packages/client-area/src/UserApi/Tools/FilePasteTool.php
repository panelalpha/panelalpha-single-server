<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `file_paste`: files and directories of a project copied or moved into a
 * directory, as the file manager pastes them.
 */
final class FilePasteTool extends FileManagerTool
{
    public const string NAME = 'file_paste';

    public const string ROUTE = 'client-area.file_manager.paste';

    public const string METHOD = 'POST';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Copy or move files',
            'description' => 'Copy or move files and directories of a project into a directory.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory to put them in.'),
                    'mode' => ['type' => 'string', 'enum' => ['copy', 'move'], 'description' => '`copy` keeps them where they are, `move` takes them away.'],
                    'directories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Directories, from the project\'s home directory (not from `path`), for example `project/assets`.'],
                    'files' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Files, from the project\'s home directory (not from `path`), for example `project/README.md`.'],
                ],
                'required' => ['name', 'mode'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    public static function routeBody(): array
    {
        $paths = ['type' => 'array', 'items' => ['type' => 'string']];

        return ['content' => 'application/json', 'properties' => [
            'disk' => self::disk(),
            'path' => self::path('The directory to put them in.'),
            'clipboard' => ['type' => 'object', 'properties' => [
                'type' => ['type' => 'string', 'enum' => ['copy', 'cut'], 'description' => '`cut` moves them.'],
                'directories' => $paths,
                'files' => $paths,
            ], 'required' => ['type']],
        ], 'required' => ['clipboard']];
    }

    protected static function input(array $fields): array
    {
        return [
            'path' => $fields['path'] ?? '',
            'clipboard' => [
                'type' => ($fields['mode'] ?? null) === 'move' ? 'cut' : 'copy',
                'directories' => Payload::strings($fields['directories'] ?? null),
                'files' => Payload::strings($fields['files'] ?? null),
            ],
        ];
    }
}
