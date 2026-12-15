<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_delete`: a backup of a WordPress project deleted.
 */
final class BackupDeleteTool extends RouteTool
{
    public const string NAME = 'backup_delete';

    public const string ROUTE = 'client-area.projects.wordpress.backups.destroy';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['backupId' => 'backup_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a backup',
            'description' => 'Delete one of a WordPress project\'s backups.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'backup_id' => ['type' => 'integer', 'description' => 'The backup\'s id, as backup_list answers it.'],
                ],
                'required' => ['name', 'backup_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
