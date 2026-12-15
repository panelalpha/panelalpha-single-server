<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_settings_get`: where and when the server backs up its sites.
 */
final class ServerBackupSettingsGetTool extends RouteTool
{
    public const string NAME = 'server_backup_settings_get';

    public const string ROUTE = 'community.backups.show';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the backup settings',
            'description' => 'Read where the server stores backups and the schedule new sites are backed up on.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
