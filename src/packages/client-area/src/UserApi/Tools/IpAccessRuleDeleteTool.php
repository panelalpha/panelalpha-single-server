<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ip_access_rule_delete`: an IP rule of the project, removed.
 */
final class IpAccessRuleDeleteTool extends RouteTool
{
    public const string NAME = 'ip_access_rule_delete';

    public const string ROUTE = 'client-area.projects.site_protection.ip_rules.destroy';

    public const string TOOLSET = 'site-protection';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove an IP rule from a project',
            'description' => 'Remove one of the project\'s IP rules by its `id`, as site_protection_get lists it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'rule' => ['type' => 'string', 'description' => 'The rule\'s id.'],
                ],
                'required' => ['name', 'rule'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
