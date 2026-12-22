<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_backup_settings_set`: the Engine's
 * `PUT /system/backup-settings`, on the panel's own server.
 */
final class SystemBackupSettingsSetTool extends AccountEngineTool
{
    public const string NAME = 'system_backup_settings_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/backup-settings';

    public const array BODY = [
        'nice' => 'nice',
        'ionice_class' => 'ionice_class',
        'deleted_project_backup_days' => 'deleted_project_backup_days',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set how hard backups and restores may push on this host, and how long kept backups stay',
            'description' => 'Lowers or restores the priority of backup and restore archive commands on this host, or sets how many days the backups kept from deleted projects stay (deleted_project_backup_days, 0 = until deleted). Only the fields given are changed; null switches a priority off, or puts the default retention back. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'nice' => [
                    'description' => 'null switches it off.',
                    'minimum' => 0,
                    'maximum' => 19,
                    'type' => [
                        'integer',
                        'null',
                    ],
                ],
                'ionice_class' => [
                    'description' => 'null switches it off. One of: 2, 3.',
                    'type' => [
                        'integer',
                        'null',
                    ],
                ],
                'deleted_project_backup_days' => [
                    'description' => 'Days the backups kept from deleted projects stay; 0 until they are deleted. null puts the default back.',
                    'minimum' => 0,
                    'maximum' => 3650,
                    'type' => [
                        'integer',
                        'null',
                    ],
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
