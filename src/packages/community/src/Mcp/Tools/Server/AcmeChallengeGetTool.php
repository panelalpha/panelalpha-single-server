<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `acme_challenge_get`: the Engine's
 * `GET /domains/{domain}/http-acme-challenges/{token}`, on the panel's own server.
 */
final class AcmeChallengeGetTool extends AccountEngineTool
{
    public const string NAME = 'acme_challenge_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/domains/{domain}/http-acme-challenges/{token}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a single HTTP-01 ACME challenge',
            'description' => 'Get a single HTTP-01 ACME challenge.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'token' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
                'token',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
