<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `file_manager_info`: what the file manager takes, such as the largest
 * upload.
 */
final class FileManagerInfoTool extends FileManagerTool
{
    public const string NAME = 'file_manager_info';

    public const string ROUTE = 'client-area.file_manager.initialize';

    public const string ACCESS = 'read';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the file manager limits',
            'description' => 'Read what a project\'s file manager takes, such as the largest file it uploads.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
