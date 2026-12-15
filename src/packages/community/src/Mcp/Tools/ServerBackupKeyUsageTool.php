<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_key_usage`: how many of the server's backups still need one
 * backup key, named by its fingerprint; never the key.
 */
final class ServerBackupKeyUsageTool extends RouteTool
{
    public const string NAME = 'server_backup_key_usage';

    public const string ROUTE = 'community.backup_key.usage';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Count the backups that need a backup key',
            'description' => 'Count what still needs one backup key, named by its fingerprint (as server_backup_key_get lists it): `backups` is the number of the server\'s backups, the ones kept from deleted projects included, whose manifest is protected with it. `backups_unknown` backups were written before the server recorded this and may still need an earlier key; a server in `engines_not_counted` does not say and one in `engines_unread` did not answer, so its backups are not counted. Check it before an earlier key is removed: a backup protected with a key nobody holds cannot be restored. Never returns a key.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'fingerprint' => ['type' => 'string', 'pattern' => '^[0-9a-f]{16}$', 'description' => 'The key\'s fingerprint: 16 hexadecimal characters.'],
                ],
                'required' => ['fingerprint'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
