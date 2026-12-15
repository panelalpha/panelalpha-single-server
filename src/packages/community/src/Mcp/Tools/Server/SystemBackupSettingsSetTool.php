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
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set how hard backups and restores may push on this host',
            'description' => 'Lowers or restores the priority of backup and restore archive commands on this host. Only the fields given are changed; null switches that half off. Refused 403 for a project-scoped token.',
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
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
