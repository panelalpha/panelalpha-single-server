<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_overlay_set`: set a project's overlay, the Engine's
 * `PUT /projects/{username}/overlay`.
 */
final class ProjectOverlaySetTool extends EngineTool
{
    public const string NAME = 'project_overlay_set';

    public const string TOOLSET = 'overlay';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/overlay';

    public const array BODY = [
        'html' => 'html',
        'position' => 'position',
        'show_global' => 'show_global',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a project\'s overlay',
            'description' => 'Sets the HTML overlay (a banner, a script) the host proxy writes into every HTML page of the project, before </body> or </head>, and whether the global overlay shows there too. Replaces the previous settings.',
            'inputSchema' => self::input([
                'html' => [
                    'description' => 'The project\'s own overlay HTML; null for none.',
                    'type' => [
                        'string',
                        'null',
                    ],
                ],
                'position' => [
                    'description' => 'Defaults to body_end. One of: body_end, head_end.',
                    'type' => 'string',
                ],
                'show_global' => [
                    'description' => 'Whether the global overlay shows on this project. Defaults to true.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
