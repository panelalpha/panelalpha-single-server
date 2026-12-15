<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_backup_settings_get`: the Engine's
 * `GET /system/backup-settings`, on the panel's own server.
 */
final class SystemBackupSettingsGetTool extends AccountEngineTool
{
    public const string NAME = 'system_backup_settings_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/backup-settings';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the backup and restore load settings',
            'description' => 'Reports how hard backups and restores may push on this host: the niceness (0-19) and IO class (2 best-effort, 3 idle) their archive commands run at, null when they run at the engine\'s own priority. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
