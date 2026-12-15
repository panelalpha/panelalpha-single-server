<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_backup_key_sync`: the server is given the panel's backup key again where it lacks it.
 */
final class ServerBackupKeySyncTool extends RouteTool
{
    public const string NAME = 'server_backup_key_sync';

    public const string ROUTE = 'community.backup_key.sync';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Synchronise the backup key',
            'description' => 'Check which backup key the server holds and give it the panel\'s again when it lacks it or can no longer read it. Answers the status; never a key.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
