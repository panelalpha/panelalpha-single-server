<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_store_set`: where the server stores backups.
 */
final class ServerBackupStoreSetTool extends RouteTool
{
    public const string NAME = 'server_backup_store_set';

    public const string ROUTE = 'community.backups.store';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the backup storage',
            'description' => 'Set where the server stores backups: a local directory, S3, SFTP, FTP or FTPS, with its credentials.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'driver' => ['type' => 'string', 'enum' => ['local', 's3', 'sftp', 'ftp', 'ftps']],
                    'location' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The directory or bucket path.'],
                    'credentials' => ['type' => 'object', 'description' => 'S3: access_key_id, secret_access_key, region, endpoint, use_path_style_endpoint, prefix. FTP and FTPS: host, port, username, password. SFTP: host, port, username, and password or private_key (with passphrase).'],
                ],
                'required' => ['driver', 'location'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
