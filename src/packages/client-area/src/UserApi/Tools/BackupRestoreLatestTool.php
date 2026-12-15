<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_restore_latest`: a WordPress project restored from its newest backup.
 */
final class BackupRestoreLatestTool extends RouteTool
{
    public const string NAME = 'backup_restore_latest';

    public const string ROUTE = 'client-area.projects.wordpress.backups.restore_latest';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    /** It throws away for good what it replaces or removes: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool CONFIRMS = true;

    public const array FIELDS = ['backupId' => 'backup_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Restore the latest backup',
            'description' => 'Restore a WordPress project from its newest restorable backup: the files and databases the backup holds replace the current ones, which are lost. Give the backup you expect to restore as `backup_id` (backup_latest_get answers it). `restoreDirectory` / `restoreDatabase` pick less than the whole backup, as backup_restore takes them. Refused while a restore is running or when there is no backup to restore.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'backup_id' => ['type' => 'integer', 'description' => 'The backup you expect to restore, as backup_latest_get answers it; refused when a newer backup has become the latest.'],
                    'restoreDatabase' => ['type' => 'boolean', 'description' => 'With restoreDirectory: true to restore the database. Leave both out to restore all the backup holds.'],
                    'restoreDirectory' => ['type' => 'boolean', 'description' => 'With restoreDatabase: true to restore the files. Leave both out to restore all the backup holds.'],
                    'deleteExistingFiles' => ['type' => 'boolean', 'description' => 'False to keep files the backup does not have; by default they are deleted.'],
                ],
                'required' => ['name', 'backup_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
