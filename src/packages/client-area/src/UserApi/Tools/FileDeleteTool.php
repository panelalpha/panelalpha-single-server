<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `file_delete`: files and directories of a project deleted, as the file
 * manager deletes them.
 */
final class FileDeleteTool extends FileManagerTool
{
    public const string NAME = 'file_delete';

    public const string ROUTE = 'client-area.file_manager.delete';

    public const string METHOD = 'POST';

    public const bool DELETES = true;

    /** It throws away for good what it replaces or removes: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool CONFIRMS = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete files',
            'description' => 'Delete files and directories of a project, directories with all they hold. This cannot be undone. A path that is not there makes the call an error naming it and the paths that were deleted.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'paths' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string'], 'description' => 'The files and directories, from the project\'s home directory.'],
                ],
                'required' => ['name', 'paths'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    public static function routeBody(): array
    {
        return ['content' => 'application/json', 'properties' => [
            'disk' => self::disk(),
            'items' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'properties' => ['path' => self::path('A file or directory, from the project\'s home directory.')], 'required' => ['path']]],
        ], 'required' => ['items']];
    }

    protected static function input(array $fields): array
    {
        return ['items' => array_map(static fn (string $path): array => ['path' => $path], Payload::strings($fields['paths'] ?? null))];
    }
}
