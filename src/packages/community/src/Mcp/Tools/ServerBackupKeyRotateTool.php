<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_key_rotate`: a new current backup key; the replaced one is kept for reading.
 */
final class ServerBackupKeyRotateTool extends RouteTool
{
    public const string NAME = 'server_backup_key_rotate';

    public const string ROUTE = 'community.backup_key.rotate';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rotate the backup key',
            'description' => 'Make a new backup key the current one; the replaced key is kept for restoring older backups. The key is never returned: tell the owner to export a new recovery file in the panel (Settings > Backup key). Ask the owner to confirm first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
