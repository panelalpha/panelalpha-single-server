<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `backup_schedule_delete`: delete the automatic backup schedule of a project, the Engine's
 * `DELETE /projects/{username}/backup-schedule`.
 */
final class BackupScheduleDeleteTool extends EngineTool
{
    public const string NAME = 'backup_schedule_delete';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/backup-schedule';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete the automatic backup schedule of a project',
            'description' => 'Idempotent: answers 204 whether or not the project had a schedule. The schedule goes and no automatic backup is taken until a new one is set; the backups it already took stay. This cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
