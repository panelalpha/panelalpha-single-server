<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_inspect`: inspect a project's deployed application files, the Engine's
 * `GET /projects/{username}/inspect`.
 */
final class ProjectInspectTool extends EngineTool
{
    public const string NAME = 'project_inspect';

    public const string TOOLSET = 'deploy';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/inspect';

    public const array QUERY = [
        'subdirectory' => 'subdirectory',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Inspect a project\'s deployed application files',
            'description' => 'What the project\'s files are - stack, ports, services, the commands a deploy would run - next to what the last deploy recorded, and where the two differ. Ports are read from the files present at this moment and are known for sure only after a deploy: call it again once the task is completed. .env values are never returned, only their names.',
            'inputSchema' => self::input([
                'subdirectory' => [
                    'description' => 'Directory under the account home. Default: project.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
