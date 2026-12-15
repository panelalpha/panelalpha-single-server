<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_list`: a WordPress project's backups.
 */
final class BackupListTool extends RouteTool
{
    public const string NAME = 'backup_list';

    public const string ROUTE = 'client-area.projects.wordpress.backups.index';

    public const string TOOLSET = 'backups';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List backups',
            'description' => 'List a WordPress project\'s backups, newest first, each with its id, kind and note.',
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
