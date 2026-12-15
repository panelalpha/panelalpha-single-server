<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `backup_restorable_list`: the backups a new project can be made from.
 */
final class BackupRestorableListTool extends RouteTool
{
    public const string NAME = 'backup_restorable_list';

    public const string ROUTE = 'client-area.backups.restorable';

    public const string TOOLSET = 'backups';

    public const string SCOPE = self::ACCOUNT;

    public const string SUMMARY = 'List the backups you can create a project from';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List backups to create a project from',
            'description' => 'List the backups of your projects that a new project can be made from (project_create_from_backup), newest first: each with its `id`, its project\'s `instance_id` and `domain`, its date, size and kind. Only completed backups of both the files and the databases are listed (where the server cannot restore them yet, only those of container projects), and only when one of your services allows creating a project from a backup. `server_id` is the server that keeps the backup and `other_server_ids` the other servers it can be restored on (a service_list `server_id`); empty for a backup kept on its server\'s own disk.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
            'annotations' => self::annotations(),
        ];
    }
}
