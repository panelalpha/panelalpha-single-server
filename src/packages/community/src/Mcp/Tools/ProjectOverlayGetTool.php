<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_overlay_get`: read a project's overlay, the Engine's
 * `GET /projects/{username}/overlay`.
 */
final class ProjectOverlayGetTool extends EngineTool
{
    public const string NAME = 'project_overlay_get';

    public const string TOOLSET = 'overlay';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/overlay';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s overlay',
            'description' => 'The project\'s own overlay, whether it shows the global one, the global one, and whether any overlay reaches its pages.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
