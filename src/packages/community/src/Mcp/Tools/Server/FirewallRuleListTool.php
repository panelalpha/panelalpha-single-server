<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_rule_list`: the Engine's
 * `GET /firewall/rules`, on the panel's own server.
 */
final class FirewallRuleListTool extends AccountEngineTool
{
    public const string NAME = 'firewall_rule_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/firewall/rules';

    public const array QUERY = [
        'scope' => 'scope',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List firewall rules',
            'description' => 'In the order the firewall evaluates them. Rules marked managed are the ports the engine itself needs. Host rules by default; scope=published lists the rules for ports Docker publishes. A deny in both scopes is in both lists, once, with scope both.',
            'inputSchema' => self::input([
                'scope' => [
                    'description' => 'host: the host\'s own ports. published: ports Docker publishes, matched on the container\'s port. One of: host, published.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
