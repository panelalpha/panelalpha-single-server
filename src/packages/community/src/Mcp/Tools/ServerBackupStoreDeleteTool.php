<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_store_delete`: the server's backup storage, removed.
 */
final class ServerBackupStoreDeleteTool extends RouteTool
{
    public const string NAME = 'server_backup_store_delete';

    public const string ROUTE = 'community.backups.store.destroy';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove the backup storage',
            'description' => 'Remove the server\'s backup storage; backups are no longer stored there.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
