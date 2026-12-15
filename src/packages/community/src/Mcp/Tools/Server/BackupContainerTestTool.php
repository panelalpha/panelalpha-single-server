<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_test`: the Engine's
 * `POST /backup-containers/{id}/test`, on the panel's own server.
 */
final class BackupContainerTestTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_test';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/backup-containers/{id}/test';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Test backup container connectivity',
            'description' => 'Writes and removes a probe file. A failure answers 422 with `message`: the driver, host and location, then the storage\'s own error, its secrets masked.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
