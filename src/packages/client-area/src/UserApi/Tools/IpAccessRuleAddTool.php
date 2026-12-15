<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ip_access_rule_add`: an IP rule of the project: an address or range let in or kept out.
 */
final class IpAccessRuleAddTool extends RouteTool
{
    public const string NAME = 'ip_access_rule_add';

    public const string ROUTE = 'client-area.projects.site_protection.ip_rules.store';

    public const string TOOLSET = 'site-protection';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an IP rule to a project',
            'description' => 'Let in (`allow`) or keep out (`deny`) an IPv4/IPv6 address or a CIDR range on every domain of the project. Denied addresses are always refused; once there is any allow rule, every address that is not allowed is refused too, so add your own address first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'action' => ['type' => 'string', 'enum' => ['allow', 'deny'], 'description' => 'allow or deny.'],
                    'address' => ['type' => 'string', 'maxLength' => 64, 'description' => 'An address or a CIDR range, for example `203.0.113.7` or `203.0.113.0/24`.'],
                    'note' => ['type' => 'string', 'maxLength' => 255, 'description' => 'What the rule is for.'],
                ],
                'required' => ['name', 'action', 'address'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
