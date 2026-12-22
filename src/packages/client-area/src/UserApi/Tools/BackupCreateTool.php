<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_create`: a backup of a WordPress project taken.
 */
final class BackupCreateTool extends RouteTool
{
    public const string NAME = 'backup_create';

    public const string ROUTE = 'client-area.projects.wordpress.backups.store';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Take a backup',
            'description' => 'Take a backup of a WordPress project\'s files, database or both; it runs in the background.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'backupDirectory' => ['type' => 'boolean', 'description' => 'True to back up the files.'],
                    'backupDatabase' => ['type' => 'boolean', 'description' => 'True to back up the database.'],
                    'backupNote' => ['type' => 'string', 'description' => 'A note to find it by.'],
                    'note' => ['type' => 'string', 'description' => 'The same as backupNote, under the name a backup answers it by; backupNote wins when both are sent.'],
                    'retry_id' => ['type' => 'integer', 'description' => 'A failed backup\'s id, to take it again.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
