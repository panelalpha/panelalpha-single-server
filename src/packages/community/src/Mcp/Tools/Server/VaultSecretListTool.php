<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `vault_secret_list`: the Engine's
 * `GET /vault/secrets`, on the panel's own server.
 */
final class VaultSecretListTool extends AccountEngineTool
{
    public const string NAME = 'vault_secret_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/vault/secrets';

    public const array QUERY = [
        'type' => 'type',
        'scope' => 'scope',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List vault entries',
            'description' => 'Entries, newest first. **The secret is never included** and cannot be read back by any endpoint -- this is the inventory, not the values. Each row carries `ref` (`vault:<key>`, what a request passes and what status or delete take), `type`, `scope`, `project` (the project a `project` entry belongs to, null until one claims it), `purpose`, `status` (pending, filled or abandoned) and the dates. `purpose` is what tells entries of the same type apart.',
            'inputSchema' => self::input([
                'type' => [
                    'description' => 'Only entries of this type.',
                    'type' => 'string',
                ],
                'scope' => [
                    'description' => 'Only entries of this scope. One of: project, global.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
