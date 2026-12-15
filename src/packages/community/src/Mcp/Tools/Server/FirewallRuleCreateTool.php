<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `firewall_rule_create`: the Engine's
 * `POST /firewall/rules`, on the panel's own server.
 */
final class FirewallRuleCreateTool extends AccountEngineTool
{
    public const string NAME = 'firewall_rule_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/firewall/rules';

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
            'title' => 'Add a firewall rule',
            'description' => 'A deny rule is placed above every allow rule, so it wins; an allow rule goes last. An inbound deny covers the host\'s ports and the ports Docker publishes (scope both, as a fail2ban ban does) unless scope published is asked for. A rule needs a port, a source or a destination. A rule that matches the same traffic as one already there, whatever its action or comment, is refused naming that rule, which is left as it is. Do not open a port for an application: sites are reached through the engine\'s webserver.',
            'inputSchema' => self::input([
                'action' => [
                    'description' => 'One of: allow, deny.',
                    'type' => 'string',
                ],
                'scope' => [
                    'description' => 'Default host: the host\'s own ports. published: ports Docker publishes; port and destination are the container\'s, and direction is in. Neither scope reaches the other. An inbound deny sent without a scope is both; a scope that is sent is kept, except both on an outbound rule, which is host. One of: host, published, both.',
                    'type' => 'string',
                ],
                'direction' => [
                    'description' => 'Default in. both: traffic from source coming in and to source going out, as one rule; needs source and no destination. One of: in, out, both.',
                    'type' => 'string',
                ],
                'protocol' => [
                    'description' => 'Omit for both. Required with a port range or list. One of: tcp, udp.',
                    'type' => 'string',
                ],
                'port' => [
                    'description' => 'Destination port, range (30000:30009) or comma list; at most 15 ports in one rule, a range counting as two. Example: 22.',
                    'type' => 'string',
                ],
                'source' => [
                    'description' => 'IPv4/IPv6 address or CIDR. Omit for any. Example: 203.0.113.7.',
                    'type' => 'string',
                ],
                'destination' => [
                    'description' => 'IPv4/IPv6 address or CIDR. Omit for any.',
                    'type' => 'string',
                ],
                'comment' => [
                    'description' => 'One line, without \'. Also refused, as ufw would read it as part of the rule: a comment that is only in, out, log or log-all, and on an incoming deny or a published-port rule, one that is only delete or that has in or out followed by more words (delete everything is kept). A comment that starts with by Fail2Ban, which marks the bans fail2ban makes, is refused.',
                    'type' => 'string',
                ],
                'confirm' => [
                    'description' => 'A deny that covers the caller\'s own address on the engine\'s SSH port, or on its API port without naming a port, is refused unless this is true. A deny whose port, range or list includes the engine API port is always refused; a deny with no port blocks its address from every port, the API port included, and is added with a warning for each port the engine opened that it covers.',
                    'type' => 'boolean',
                ],
            ], [
                'action',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
