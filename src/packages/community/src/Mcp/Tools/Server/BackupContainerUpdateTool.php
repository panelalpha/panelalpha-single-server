<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_update`: the Engine's
 * `PUT /backup-containers/{id}`, on the panel's own server.
 */
final class BackupContainerUpdateTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/backup-containers/{id}';

    public const array BODY = [
        'name' => 'name',
        'driver' => 'driver',
        'location' => 'location',
        'credentials' => 'credentials',
        'default' => 'default',
        'read_only' => 'read_only',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update a backup container',
            'description' => 'Update a backup container.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'name' => [
                    'maxLength' => 255,
                    'type' => 'string',
                ],
                'driver' => [
                    'description' => 'One of: local, s3, ftp, ftps, sftp.',
                    'type' => 'string',
                ],
                'location' => [
                    'description' => 'A store that holds backups keeps its driver and location: changing either is refused with 409 `container_has_backups`, as its backups would no longer be found.',
                    'type' => 'string',
                ],
                'credentials' => [
                    'description' => 'The keys the driver takes; any other key is refused. s3: access_key_id and secret_access_key (required), region, endpoint, use_path_style_endpoint, prefix. ftp and ftps: host and username (required), password, port. sftp: host and username (required), password, private_key, passphrase, port. secret_access_key, password, private_key and passphrase also take a `vault:<key>` reference to a global vault entry in place of the secret. Not used by local.',
                    'type' => 'object',
                ],
                'default' => [
                    'description' => 'Make this store the default one the host backs up into; the store that was the default stops being it. Read back as `default`. Refused with 409 `backup_container_read_only` for a read-only store.',
                    'type' => 'boolean',
                ],
                'read_only' => [
                    'description' => 'A read-only store is only read from: listing, inspecting, downloading and restoring its backups and templates work, and everything that would write into it or delete from it is refused with 409 `backup_container_read_only` (a backup, a schedule, a template create or delete, a backup delete, deleting a project whose backups are in it). Its connection test lists the location and writes nothing. Turning it on for the default store is refused with 409 `container_is_default`: make another store the default first. Backups and templates already in the store stay and can be restored, but not deleted, until it is turned off again.',
                    'type' => 'boolean',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
