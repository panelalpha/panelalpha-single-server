<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `proxy_rule_list`: the user's proxy rules on one service.
 */
final class ProxyRuleListTool extends RouteTool
{
    public const string NAME = 'proxy_rule_list';

    public const string ROUTE = 'client-area.hosting.services.proxy_rules.index';

    public const string TOOLSET = 'containers';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List proxy rules',
            'description' => 'List your proxy rules on a service: the addresses and ports forwarded to your containers.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                ],
                'required' => ['service_id'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
