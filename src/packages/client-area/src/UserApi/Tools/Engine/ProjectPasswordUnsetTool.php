<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_password_unset`: remove site password protection from a project, the Engine's
 * `DELETE /projects/{username}/password`.
 */
final class ProjectPasswordUnsetTool extends EngineTool
{
    use RefreshesProjectMirror;

    public const string NAME = 'project_password_unset';

    public const string TOOLSET = 'site-password';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/password';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove site password protection from a project',
            'description' => 'The stored password goes and is not kept, so the site answers anyone who reaches it; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
