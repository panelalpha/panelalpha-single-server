<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_rule_update`: the Engine's
 * `PUT /firewall/rules/{id}`, on the panel's own server.
 */
final class FirewallRuleUpdateTool extends AccountEngineTool
{
    public const string NAME = 'firewall_rule_update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/rules/{id}';

    public const array BODY = [
        'action' => 'action',
        'scope' => 'scope',
        'direction' => 'direction',
        'protocol' => 'protocol',
        'port' => 'port',
        'source' => 'source',
        'destination' => 'destination',
        'comment' => 'comment',
        'confirm' => 'confirm',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Edit a firewall rule',
            'description' => 'A field not sent keeps its current value; send null to clear it. An edit that changes action or direction without sending scope gets the scope a new rule with them would get (an inbound deny is both, an outbound deny and an allow are host); a published rule stays published. The rule gets a new id when what it matches changes; an edit that would make it match the same traffic as another rule is refused.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'string',
                ],
                'action' => [
                    'description' => 'One of: allow, deny.',
                    'type' => 'string',
                ],
                'scope' => [
                    'description' => 'One of: host, published, both.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'direction' => [
                    'description' => 'One of: in, out, both.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'protocol' => [
                    'description' => 'One of: tcp, udp.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'port' => [
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'source' => [
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'destination' => [
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'comment' => [
                    'description' => 'One line, without \'. Also refused, as ufw would read it as part of the rule: a comment that is only in, out, log or log-all, and on an incoming deny or a published-port rule, one that is only delete or that has in or out followed by more words (delete everything is kept). A comment that starts with by Fail2Ban, which marks the bans fail2ban makes, is refused unless the rule has that comment already, and on a deny from an address only if the rule is a ban from that same address.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'confirm' => [
                    'description' => 'A deny that covers the caller\'s own address on the engine\'s SSH port, or on its API port without naming a port, is refused unless this is true. A deny whose port, range or list includes the engine API port is always refused; a deny with no port blocks its address from every port, the API port included, and is added with a warning for each port the engine opened that it covers.',
                    'type' => 'boolean',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
