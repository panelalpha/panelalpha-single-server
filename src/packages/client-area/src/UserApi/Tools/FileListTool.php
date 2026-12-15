<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_list`: the directories and files in one directory of a project.
 */
final class FileListTool extends FileManagerTool
{
    public const string NAME = 'file_list';

    public const string ROUTE = 'client-area.file_manager.content';

    public const string ACCESS = 'secret';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a directory',
            'description' => 'List the directories and files in one directory of a project, with their size and modification time.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
