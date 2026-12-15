<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_mkdir`: a directory made in a project.
 */
final class FileMkdirTool extends FileManagerTool
{
    public const string NAME = 'file_mkdir';

    public const string ROUTE = 'client-area.file_manager.create_directory';

    public const string METHOD = 'POST';

    public const array FIELDS = ['name' => 'directory'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a directory',
            'description' => 'Make a directory in a project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
                    'directory' => ['type' => 'string', 'description' => 'The new directory\'s name.'],
                ],
                'required' => ['name', 'directory'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
