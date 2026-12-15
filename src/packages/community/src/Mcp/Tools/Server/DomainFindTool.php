<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `domain_find`: the Engine's
 * `GET /domains/{domain}`, on the panel's own server.
 */
final class DomainFindTool extends AccountEngineTool
{
    public const string NAME = 'domain_find';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/domains/{domain}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a domain by name (system-wide)',
            'description' => 'Get a domain by name (system-wide).',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
