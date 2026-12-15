<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_move`: a file or directory of a project renamed or moved.
 */
final class FileMoveTool extends FileManagerTool
{
    public const string NAME = 'file_move';

    public const string ROUTE = 'client-area.file_manager.rename';

    public const string METHOD = 'POST';

    public const array FIELDS = ['oldName' => 'from', 'newName' => 'to'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rename or move a file',
            'description' => 'Rename or move one file or directory of a project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'from' => self::path('Its path now, from the project\'s home directory.'),
                    'to' => self::path('Its new path.'),
                ],
                'required' => ['name', 'from', 'to'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
