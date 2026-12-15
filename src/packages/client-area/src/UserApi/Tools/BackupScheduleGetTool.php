<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_schedule_get`: when a WordPress project is backed up on its own.
 */
final class BackupScheduleGetTool extends RouteTool
{
    public const string NAME = 'backup_schedule_get';

    public const string ROUTE = 'client-area.projects.wordpress.automatic_backup.show';

    public const string TOOLSET = 'backups';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the backup schedule',
            'description' => 'Read when a WordPress project is backed up on its own. `frequency` is never, daily, weekly, monthly or custom; `cron_frequency` is the schedule as a cron expression in UTC, and `cron_minute`, `cron_hour`, `cron_day_of_month` and `cron_day_of_week` are its parts (`*` for a day it does not set). `rotation` is always null: how many automatic backups are kept is the automatic-backup limit of the project\'s plan or backup container (as in PanelAlpha 1.x), not a per-project setting.',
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
