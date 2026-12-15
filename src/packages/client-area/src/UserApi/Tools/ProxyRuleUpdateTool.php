<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `proxy_rule_update`: one of the user's proxy rules, changed.
 */
final class ProxyRuleUpdateTool extends RouteTool
{
    public const string NAME = 'proxy_rule_update';

    public const string ROUTE = 'client-area.hosting.services.proxy_rules.update';

    public const string TOOLSET = 'containers';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id', 'ruleId' => 'rule_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a proxy rule',
            'description' => 'Change where one of your proxy rules forwards to, or turn it on or off.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'rule_id' => ['type' => 'integer', 'description' => 'The rule\'s id, as proxy_rule_list answers it.'],
                    'upstream_host' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The container to forward to.'],
                    'upstream_port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535, 'description' => 'The container\'s port.'],
                    'upstream_protocol' => ['type' => 'string', 'enum' => ['http', 'https']],
                    'enabled' => ['type' => 'boolean', 'description' => 'False to turn it off.'],
                    'server_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The host name the rule answers.'],
                ],
                'required' => ['service_id', 'rule_id', 'upstream_host', 'upstream_port'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
