<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_get`: the Engine's
 * `GET /backup-containers/{id}`, on the panel's own server.
 */
final class BackupContainerGetTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/backup-containers/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a backup container',
            'description' => 'Get a backup container.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
