<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `proxy_rule_get`: the Engine's
 * `GET /proxy-rules/{id}`, on the panel's own server.
 */
final class ProxyRuleGetTool extends AccountEngineTool
{
    public const string NAME = 'proxy_rule_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/proxy-rules/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a proxy rule',
            'description' => 'Show a single proxy rule.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
