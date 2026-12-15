<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_rebuild`: a deployed project rebuilt and deployed again, as the
 * Client Area's Redeploy does.
 *
 * The Engine names a deploy only when its queued task starts, so the answer
 * cannot carry its log id (`deploy_log_id` is always null).
 */
final class ProjectRebuildTool extends RouteTool
{
    public const string NAME = 'project_rebuild';

    public const string ROUTE = 'client-area.projects.redeploy';

    public const string TOOLSET = 'deploys';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Redeploy a project',
            'description' => 'Rebuild and deploy a git or files project again. The deploy is queued: the answer\'s `deploy_log_id` is null, and the deploy is listed by deploy_list once the server starts it, usually within a minute; follow it with deploy_log_get or deploy_log_live.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch, as git_branches answers it.'],
                    'strategy' => ['type' => 'string', 'enum' => ['force', 'push_first'], 'description' => 'When the server copy has changes the repository lacks: `force` drops them, `push_first` pushes them before the deploy.'],
                    'skip' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['dependencies', 'build', 'migrations']], 'description' => 'Steps to leave out of this deploy.'],
                    'deploy_staging' => ['type' => 'boolean', 'description' => 'True to deploy the project\'s staging copy instead.'],
                    'remote_filepath' => ['type' => 'string', 'description' => 'For a files project: the archive project_deploy_upload put on the server, to deploy it.'],
                    'mode' => ['type' => 'string', 'enum' => ['overwrite', 'replace'], 'description' => 'With `remote_filepath`: `overwrite` (the default) writes the archive\'s files over those of the same name and keeps every other file; `replace` makes the project the archive and removes every file it does not carry, files the app wrote there included. Ask the user which. A server whose Engine is older than 2.4.1 can only replace: leave mode out there (the answer\'s `mode` says `replace`); `overwrite` is refused.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
