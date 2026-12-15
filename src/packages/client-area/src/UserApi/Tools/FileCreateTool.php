<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_create`: an empty file made in a project.
 */
final class FileCreateTool extends FileManagerTool
{
    public const string NAME = 'file_create';

    public const string ROUTE = 'client-area.file_manager.create_file';

    public const string METHOD = 'POST';

    public const array FIELDS = ['name' => 'file'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make an empty file',
            'description' => 'Make an empty file in a project; file_write writes one with its content.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
                    'file' => ['type' => 'string', 'description' => 'The new file\'s name.'],
                ],
                'required' => ['name', 'file'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
