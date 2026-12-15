<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_delete`: the Engine's
 * `DELETE /backup-containers/{id}`, on the panel's own server.
 */
final class BackupContainerDeleteTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/backup-containers/{id}';

    public const array QUERY = [
        'delete_backups' => 'delete_backups',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a backup container',
            'description' => 'A store a project\'s enabled automatic backup schedule uses is refused with 409 naming the projects; a disabled schedule does not hold it and is removed with the store. A store that still holds backups is refused with 409 unless `delete_backups` is set, which removes the backups with the store (as an asynchronous task, answered 202 with a task_id). With `delete_backups` the backups it holds go for good; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'delete_backups' => [
                    'description' => 'Set to remove the store and its backups together; without it a non-empty store is refused with 409.',
                    'type' => 'boolean',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
