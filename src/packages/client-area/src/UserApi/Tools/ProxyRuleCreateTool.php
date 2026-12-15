<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `proxy_rule_create`: a proxy rule forwarding an address and port to a
 * container.
 */
final class ProxyRuleCreateTool extends RouteTool
{
    public const string NAME = 'proxy_rule_create';

    public const string ROUTE = 'client-area.hosting.services.proxy_rules.store';

    public const string TOOLSET = 'containers';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a proxy rule',
            'description' => 'Forward an address and port of the server to one of your containers.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'transport' => ['type' => 'string', 'enum' => ['http', 'tcp', 'udp']],
                    'listen_ip' => ['type' => 'string', 'description' => 'The address to listen on.'],
                    'listen_port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535, 'description' => 'The port to listen on.'],
                    'server_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The host name an http rule answers: one of the project\'s domains. A tcp or udp rule has none.'],
                    'username' => ['type' => 'string', 'description' => 'The project it forwards to.'],
                    'upstream_host' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The container to forward to.'],
                    'upstream_port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535, 'description' => 'The container\'s port.'],
                    'upstream_protocol' => ['type' => 'string', 'enum' => ['http', 'https']],
                    'enabled' => ['type' => 'boolean', 'description' => 'False to add it turned off.'],
                ],
                'required' => ['service_id', 'transport', 'listen_port', 'upstream_host', 'upstream_port'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
