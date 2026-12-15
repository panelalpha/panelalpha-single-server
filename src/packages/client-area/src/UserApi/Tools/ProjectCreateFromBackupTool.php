<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_create_from_backup`: a new project on one of the user's services,
 * made from a backup of one of their projects.
 */
final class ProjectCreateFromBackupTool extends RouteTool
{
    public const string NAME = 'project_create_from_backup';

    public const string ROUTE = 'client-area.projects.from_backup';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const string SUMMARY = 'Create a project from a backup';

    public const array FIELDS = ['name' => 'site_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create a project from a backup',
            'description' => 'Create a new project on one of your services (service_list) from a backup that backup_restorable_list lists, on its own domain; the backup\'s project stays as it is. The service must allow creating projects from backups and be on the backup\'s own server (`server_id`) or on one of its `other_server_ids`. Answers the new project (`username`, `id`); the restore then runs in the background. A restore onto another server also answers `meta.note`: what it does not carry over (additional domains, certificates, cron jobs, FTP/SFTP accounts, site password, access rules).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service the new project joins, as service_list answers it.'],
                    'instance_id' => ['type' => 'integer', 'description' => 'The backup\'s project, as `instance_id` in backup_restorable_list.'],
                    'backup_id' => ['type' => 'integer', 'description' => 'The backup, as `id` in backup_restorable_list.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The new project\'s domain; leave it out for a generated one where the service\'s plan generates one (a plan that asks for the domain refuses the call without it).'],
                    'site_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'A name for the site, used for the project\'s username when no domain is given.'],
                ],
                'required' => ['service_id', 'instance_id', 'backup_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
