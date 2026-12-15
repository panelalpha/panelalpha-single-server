<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_overlay_delete`: remove a project's overlay, the Engine's
 * `DELETE /projects/{username}/overlay`.
 */
final class ProjectOverlayDeleteTool extends EngineTool
{
    public const string NAME = 'project_overlay_delete';

    public const string TOOLSET = 'overlay';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/overlay';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a project\'s overlay',
            'description' => 'Removes the project\'s own overlay and shows the global one on it again. The project\'s overlay text goes and is not kept, so it has to be written again; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
