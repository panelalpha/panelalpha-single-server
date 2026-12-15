<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `vault_config_get`: the Engine's
 * `GET /vault/config`, on the panel's own server.
 */
final class VaultConfigGetTool extends AccountEngineTool
{
    public const string NAME = 'vault_config_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/vault/config';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the global secrets that are stored',
            'description' => 'Lists the global entries that have a secret pasted, as `globals` (ref, type, purpose). Any project may use one by passing its `vault:<key>`; nothing uses one unasked.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
