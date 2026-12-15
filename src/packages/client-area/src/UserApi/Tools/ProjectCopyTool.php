<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_copy`: a copy of a project made on one of the user's services.
 */
final class ProjectCopyTool extends RouteTool
{
    public const string NAME = 'project_copy';

    public const string ROUTE = 'client-area.projects.copy';

    public const string TOOLSET = 'clone';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Copy a project',
            'description' => 'Copy a project, with its files and database, to a new project in one of your own services with room for a project (service_list), the project\'s own service included. The copy keeps the project\'s domain when the service\'s server does not have it yet and is named `copied-NNNN-<domain>` otherwise. A service on the project\'s own server is copied into directly; one on another server takes the copy only when the project\'s backups go to a remote backup storage (the copy is then made from a fresh backup, without the project\'s additional domains, certificates, cron jobs, FTP/SFTP accounts, site password and access rules; the answer\'s `meta` says so). The copy runs in the background; the answer names it (`data.username`).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'service_id' => ['type' => 'integer', 'description' => 'The service to create the copy in, as service_list answers it. Required when more than one of your services can take the copy.'],
                    'user_configurable_options' => ['type' => 'object', 'description' => 'The service\'s options for the copy, such as `hosting_plan`.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
