<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_restore`: a WordPress project restored from one of its backups.
 *
 * The two part flags pick what the restore brings back, and the route refuses a body that picks neither ("Choose
 * files or databases to restore."), so the REST reference says one of them is required although neither is required
 * on its own.
 */
final class BackupRestoreTool extends RouteTool
{
    public const string NAME = 'backup_restore';

    public const string ROUTE = 'client-area.projects.wordpress.backups.restore';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    /** It throws away for good what it replaces or removes: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool CONFIRMS = true;

    public const array PARAMETERS = ['backupId' => 'backup_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Restore a backup',
            'description' => 'Restore a WordPress project\'s files, database or both from a backup. Give at least one of `restoreDirectory` and `restoreDatabase` as `true`: a call with neither is refused with 422 "Choose files or databases to restore." What the backup replaces is lost.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'backup_id' => ['type' => 'integer', 'description' => 'The backup\'s id, as backup_list answers it.'],
                    'restoreDatabase' => ['type' => 'boolean', 'description' => 'True to restore the database. Give it, `restoreDirectory` or both.'],
                    'restoreDirectory' => ['type' => 'boolean', 'description' => 'True to restore the files. Give it, `restoreDatabase` or both.'],
                    'deleteExistingFiles' => ['type' => 'boolean', 'description' => 'False to keep files the backup does not have; by default they are deleted.'],
                ],
                'required' => ['name', 'backup_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
