<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `acme_challenge_create`: the Engine's
 * `POST /domains/{domain}/http-acme-challenges`, on the panel's own server.
 */
final class AcmeChallengeCreateTool extends AccountEngineTool
{
    public const string NAME = 'acme_challenge_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/domains/{domain}/http-acme-challenges';

    public const array BODY = [
        'token' => 'token',
        'content' => 'content',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create an HTTP-01 ACME challenge',
            'description' => 'Create an HTTP-01 ACME challenge.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'token' => [
                    'type' => 'string',
                ],
                'content' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
                'token',
                'content',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
