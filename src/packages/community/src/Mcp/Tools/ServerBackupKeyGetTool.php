<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_key_get`: the backup key's state, by fingerprint; never the key.
 */
final class ServerBackupKeyGetTool extends RouteTool
{
    public const string NAME = 'server_backup_key_get';

    public const string ROUTE = 'community.backup_key.show';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the backup key status',
            'description' => 'Read whether the panel has a backup key, the key that protects the passwords written into backup manifests: its state (off, waiting, active), its fingerprint, the earlier keys kept for reading, and what the server holds. Never returns a key.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
