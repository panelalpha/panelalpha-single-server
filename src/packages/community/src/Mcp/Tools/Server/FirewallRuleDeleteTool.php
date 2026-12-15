<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_rule_delete`: the Engine's
 * `DELETE /firewall/rules/{id}`, on the panel's own server.
 */
final class FirewallRuleDeleteTool extends AccountEngineTool
{
    public const string NAME = 'firewall_rule_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/rules/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a firewall rule',
            'description' => 'The rule goes and is not kept anywhere, so the traffic it matched is no longer filtered by it. This cannot be undone. Ask the operator to confirm first.',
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
