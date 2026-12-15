<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `acme_challenge_list`: the Engine's
 * `GET /domains/{domain}/http-acme-challenges`, on the panel's own server.
 */
final class AcmeChallengeListTool extends AccountEngineTool
{
    public const string NAME = 'acme_challenge_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/domains/{domain}/http-acme-challenges';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List HTTP-01 ACME challenges for a domain',
            'description' => 'List HTTP-01 ACME challenges for a domain.',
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
