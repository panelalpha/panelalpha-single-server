<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_trusted_delete`: the Engine's
 * `DELETE /firewall/trusted/{id}`, on the panel's own server.
 */
final class FirewallTrustedDeleteTool extends AccountEngineTool
{
    public const string NAME = 'firewall_trusted_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/trusted/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Stop trusting an address',
            'description' => 'The trusted entry goes and is not kept, so the address has to be trusted again. This cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'string',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
