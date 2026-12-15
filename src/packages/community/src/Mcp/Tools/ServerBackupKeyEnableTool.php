<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_key_enable`: the panel's backup key, made and given to the server.
 */
final class ServerBackupKeyEnableTool extends RouteTool
{
    public const string NAME = 'server_backup_key_enable';

    public const string ROUTE = 'community.backup_key.enable';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Enable the backup key',
            'description' => 'Make the panel\'s backup key and give it to the server, which then seals the passwords in the manifests of new backups with it. The key is never returned: tell the owner to export the recovery file in the panel (Settings > Backup key) right away, since a backup sealed with a lost key cannot be restored on another server. Refused when a key exists. Ask the owner to confirm first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
