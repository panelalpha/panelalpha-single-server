<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_create`: the Engine's
 * `POST /backup-containers`, on the panel's own server.
 */
final class BackupContainerCreateTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/backup-containers';

    public const array BODY = [
        'name' => 'name',
        'driver' => 'driver',
        'location' => 'location',
        'credentials' => 'credentials',
        'read_only' => 'read_only',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create a backup container',
            'description' => 'Create a backup container.',
            'inputSchema' => self::input([
                'name' => [
                    'maxLength' => 255,
                    'type' => 'string',
                ],
                'driver' => [
                    'description' => 'One of: local, s3, ftp, ftps, sftp.',
                    'type' => 'string',
                ],
                'location' => [
                    'type' => 'string',
                ],
                'credentials' => [
                    'description' => 'The keys the driver takes; any other key is refused. s3: access_key_id and secret_access_key (required), region, endpoint, use_path_style_endpoint, prefix. ftp and ftps: host and username (required), password, port. sftp: host and username (required), password, private_key, passphrase, port. secret_access_key, password, private_key and passphrase also take a `vault:<key>` reference to a global vault entry in place of the secret. Not used by local.',
                    'type' => 'object',
                ],
                'read_only' => [
                    'description' => 'A read-only store is only read from: listing, inspecting, downloading and restoring its backups and templates work, and everything that would write into it or delete from it is refused with 409 `backup_container_read_only` (a backup, a schedule, a template create or delete, a backup delete, deleting a project whose backups are in it). Its connection test lists the location and writes nothing. Default false. A read-only store never becomes the default one.',
                    'type' => 'boolean',
                ],
            ], [
                'name',
                'driver',
                'location',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
