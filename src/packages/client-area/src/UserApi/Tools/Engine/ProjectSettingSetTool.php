<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_setting_set`: set one project setting, the Engine's
 * `PUT /projects/{username}/settings/{key}`.
 */
final class ProjectSettingSetTool extends EngineTool
{
    public const string NAME = 'project_setting_set';

    public const string TOOLSET = 'project-settings';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/settings/{key}';

    public const array PATH = [
        'key' => 'key',
    ];

    public const array BODY = [
        'value' => 'value',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set one project setting',
            'description' => 'A Cloudflare API token is verified against Cloudflare before it is stored, and the account it belongs to comes back in the response. `serve` (`static`, `spa` or `server`) and `output-directory` (a folder inside the application, such as `dist`) say how a build made on the host is served from the next deploy, over what detection and the build decide. `workload` (web or worker) redeploys a deployed project that runs as the other one, and `task_id` is that deploy: a worker gives up its domain and every rule to it, a web project gets its domain back.',
            'inputSchema' => self::input([
                'key' => [
                    'type' => 'string',
                    // The key is a path segment, and every setting key is short.
                    'maxLength' => 255,
                ],
                'value' => [
                    'description' => 'The value to store.',
                    'type' => 'string',
                ],
            ], [
                'key',
                'value',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
