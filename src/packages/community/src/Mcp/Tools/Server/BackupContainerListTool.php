<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `backup_container_list`: the Engine's
 * `GET /backup-containers`, on the panel's own server.
 */
final class BackupContainerListTool extends AccountEngineTool
{
    public const string NAME = 'backup_container_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/backup-containers';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List backup containers',
            'description' => 'List backup containers.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
