<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_setting_delete`: clear one project setting, the Engine's
 * `DELETE /projects/{username}/settings/{key}`.
 */
final class ProjectSettingDeleteTool extends EngineTool
{
    public const string NAME = 'project_setting_delete';

    public const string TOOLSET = 'project-settings';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/settings/{key}';

    public const array PATH = [
        'key' => 'key',
    ];

    public const array QUERY = [
        'force' => 'force',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Clear one project setting',
            'description' => 'Clearing a Cloudflare API token is refused while the project still has Cloudflare tunnels, unless `force` is true, which tears them down first. The stored value goes and is not kept anywhere; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'key' => [
                    'type' => 'string',
                    'maxLength' => 255,
                ],
                'force' => [
                    'description' => 'Tear down Cloudflare tunnels that depend on this value.',
                    'type' => 'boolean',
                ],
            ], [
                'key',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
