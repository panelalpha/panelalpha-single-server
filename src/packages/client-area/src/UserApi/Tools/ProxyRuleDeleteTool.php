<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `proxy_rule_delete`: one of the user's proxy rules, deleted.
 */
final class ProxyRuleDeleteTool extends RouteTool
{
    public const string NAME = 'proxy_rule_delete';

    public const string ROUTE = 'client-area.hosting.services.proxy_rules.destroy';

    public const string TOOLSET = 'containers';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id', 'ruleId' => 'rule_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a proxy rule',
            'description' => 'Delete one of your proxy rules.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'rule_id' => ['type' => 'integer', 'description' => 'The rule\'s id, as proxy_rule_list answers it.'],
                ],
                'required' => ['service_id', 'rule_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
