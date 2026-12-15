<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_setting_get`: get one project setting, the Engine's
 * `GET /projects/{username}/settings/{key}`.
 */
final class ProjectSettingGetTool extends EngineTool
{
    public const string NAME = 'project_setting_get';

    public const string TOOLSET = 'project-settings';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/settings/{key}';

    public const array PATH = [
        'key' => 'key',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get one project setting',
            'description' => 'A secret comes back redacted, never in full.',
            'inputSchema' => self::input([
                'key' => [
                    'type' => 'string',
                    'maxLength' => 255,
                ],
            ], [
                'key',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
