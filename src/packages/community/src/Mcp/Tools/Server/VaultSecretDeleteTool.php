<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `vault_secret_delete`: the Engine's
 * `DELETE /vault/secrets/{ref}`, on the panel's own server.
 */
final class VaultSecretDeleteTool extends AccountEngineTool
{
    public const string NAME = 'vault_secret_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/vault/secrets/{ref}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a vault entry',
            'description' => 'Removes the entry and its secret. References to it stop resolving. This is also how a secret is *replaced*: a stored secret can never be overwritten, so delete it and create a new one. `ref` is its `vault:<key>`. A project that already used it keeps the copy it stored. The secret\'s value is gone and the engine keeps no copy of it; this cannot be undone. Ask the operator to confirm first.',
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
