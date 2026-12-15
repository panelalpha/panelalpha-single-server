<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `vault_secret_status`: the Engine's
 * `GET /vault/secrets/{ref}`, on the panel's own server.
 */
final class VaultSecretStatusTool extends AccountEngineTool
{
    public const string NAME = 'vault_secret_status';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/vault/secrets/{ref}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get one vault entry by its reference',
            'description' => 'The status of one entry. `ref` is its `vault:<key>`. The secret is never included.',
            'inputSchema' => self::input([
                'ref' => [
                    'type' => 'string',
                ],
            ], [
                'ref',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
