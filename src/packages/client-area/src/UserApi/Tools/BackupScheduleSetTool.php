<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_schedule_set`: when a WordPress project is backed up on its own.
 */
final class BackupScheduleSetTool extends RouteTool
{
    public const string NAME = 'backup_schedule_set';

    public const string ROUTE = 'client-area.projects.wordpress.automatic_backup.update';

    public const string TOOLSET = 'backup-schedule';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the backup schedule',
            'description' => 'Set when a WordPress project is backed up on its own: `never`; `daily`, `weekly` or `monthly` at `cron_hour`:`cron_minute` (UTC, with `cron_day_of_week` or `cron_day_of_month`); or `custom` with a cron expression in `cron_frequency`. A custom schedule that is not a valid cron expression is refused with 422 "The automatic backup frequency settings are invalid.". How many automatic backups are kept is not set here: it is the automatic-backup limit of the project\'s plan or backup container, set in the Admin Area.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'frequency' => ['type' => 'string', 'enum' => ['never', 'daily', 'weekly', 'monthly', 'custom'], 'description' => 'How often.'],
                    'cron_frequency' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Only with `custom`: a five-field cron expression in UTC, for example `30 2 * * 1-5`. Not a frequency word: for daily, weekly or monthly backups send that word as `frequency`.'],
                    'cron_hour' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 23, 'description' => 'With `daily`, `weekly` and `monthly`: the hour in UTC, 0 to 23 (default 0).'],
                    'cron_minute' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 59, 'description' => 'With `daily`, `weekly` and `monthly`: the minute, 0 to 59 (default 0).'],
                    'cron_day_of_month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 31, 'description' => 'With `monthly`: the day of the month, 1 to 31 (default 1).'],
                    'cron_day_of_week' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6, 'description' => 'With `weekly`: the day of the week, 0 (Sunday) to 6 (default 0).'],
                ],
                'required' => ['name', 'frequency'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
