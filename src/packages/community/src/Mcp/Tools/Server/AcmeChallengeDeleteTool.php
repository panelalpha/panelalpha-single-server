<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `acme_challenge_delete`: the Engine's
 * `DELETE /domains/{domain}/http-acme-challenges/{token}`, on the panel's own server.
 */
final class AcmeChallengeDeleteTool extends AccountEngineTool
{
    public const string NAME = 'acme_challenge_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/domains/{domain}/http-acme-challenges/{token}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a single HTTP-01 ACME challenge',
            'description' => 'The validation record goes and an issuance using it fails and has to be started again; this cannot be undone. Ask the operator to confirm first.',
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
