<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `php_ini_set`: update custom PHP INI settings of a project, the Engine's
 * `PUT /projects/{username}/php/custom-ini-settings`.
 */
final class PhpIniSetTool extends EngineTool
{
    public const string NAME = 'php_ini_set';

    public const string TOOLSET = 'php';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/php/custom-ini-settings';

    public const array BODY = [
        'php_version' => 'php_version',
        'settings' => 'settings',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update custom PHP INI settings of a project',
            'description' => 'PHP hosting projects only: a dind app reads php.ini from its own image, and a dind project answers 422. Each setting is written to the version\'s php.ini as given; the engine does not check the directive name, and PHP ignores a name it does not know without an error, so read the value back with `ini_get()` on the site.',
            'inputSchema' => self::input([
                'php_version' => [
                    'description' => 'Example: 8.2.',
                    'type' => 'string',
                ],
                'settings' => [
                    'description' => 'Example: {"memory_limit":"256M"}.',
                    'type' => 'object',
                ],
            ], [
                'php_version',
                'settings',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
