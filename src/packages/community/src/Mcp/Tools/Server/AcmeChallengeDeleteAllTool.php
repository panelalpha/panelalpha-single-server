<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `acme_challenge_delete_all`: the Engine's
 * `DELETE /domains/{domain}/http-acme-challenges`, on the panel's own server.
 */
final class AcmeChallengeDeleteAllTool extends AccountEngineTool
{
    public const string NAME = 'acme_challenge_delete_all';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/domains/{domain}/http-acme-challenges';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete all HTTP-01 ACME challenges for a domain',
            'description' => 'The validation records go and an issuance in progress fails and has to be started again; this cannot be undone. Ask the operator to confirm first.',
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
