<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `php_ini_get`: get custom PHP INI settings of a project, the Engine's
 * `GET /projects/{username}/php/custom-ini-settings`.
 */
final class PhpIniGetTool extends EngineTool
{
    public const string NAME = 'php_ini_get';

    public const string TOOLSET = 'php';

    public const string METHOD = 'GET';

    // The site's php.ini values: shown to whoever may change them, as a domain's PHP settings are.
    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/php/custom-ini-settings';

    public const array QUERY = [
        'php_version' => 'php_version',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get custom PHP INI settings of a project',
            'description' => 'PHP hosting projects only: a dind app reads php.ini from its own image, and a dind project answers 422.',
            'inputSchema' => self::input([
                'php_version' => [
                    'description' => 'Example: 8.2.',
                    'type' => 'string',
                ],
            ], [
                'php_version',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
