<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_settings_set`: the schedule new sites are backed up on.
 */
final class ServerBackupSettingsSetTool extends RouteTool
{
    public const string NAME = 'server_backup_settings_set';

    public const string ROUTE = 'community.backups.update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the backup schedule',
            'description' => 'Change the schedule new sites are backed up on, and how many backups are kept.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'auto_enable' => ['type' => 'boolean', 'description' => 'True to back up new sites on their own.'],
                    'frequency' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly']],
                    'hour' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 23, 'description' => 'The hour, 0 to 23.'],
                    'day_of_week' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6, 'description' => 'Weekly: the day, 0 (Sunday) to 6.'],
                    'day_of_month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 28, 'description' => 'Monthly: the day, 1 to 28.'],
                    'keep_last' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'How many backups to keep, 1 to 365.'],
                ],
                'required' => ['auto_enable', 'frequency', 'hour', 'day_of_week', 'day_of_month', 'keep_last'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
