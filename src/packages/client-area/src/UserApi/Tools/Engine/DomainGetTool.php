<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_get`: the Engine's
 * `GET /projects/{username}/domains/{domain}`.
 */
final class DomainGetTool extends EngineTool
{
    public const string NAME = 'domain_get';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a domain',
            'description' => 'Get a domain.',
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
