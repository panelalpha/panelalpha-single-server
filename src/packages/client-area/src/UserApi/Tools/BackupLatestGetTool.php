<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_latest_get`: the backup `backup_restore_latest` would restore.
 */
final class BackupLatestGetTool extends RouteTool
{
    public const string NAME = 'backup_latest_get';

    public const string ROUTE = 'client-area.projects.wordpress.backups.latest';

    public const string TOOLSET = 'backups';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the latest backup',
            'description' => 'Get the newest backup of a WordPress project that can be restored (null when none can), and whether a restore is running now. backup_restore_latest restores this backup.',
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
