<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_deploy`: a new project deployed from git or an uploaded archive,
 * as the wizard deploys it.
 */
final class ProjectDeployTool extends RouteTool
{
    public const string NAME = 'project_deploy';

    public const string ROUTE = 'client-area.projects.deploy';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const bool LISTED = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Deploy a new project',
            'description' => 'Deploy a new project from a git repository, or from an archive project_files_upload put on the server. With `git` and no `domain_id` it creates the container project and deploys it in one step; with a `domain_id` it finishes the project service_domain_create made. Answers the project; its username is `server_account_details.username`.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain_id' => ['type' => 'integer', 'description' => 'The project service_domain_create made (its `id`); required for `files`.'],
                    'source_type' => ['type' => 'string', 'enum' => ['git', 'files']],
                    'repo_url' => ['type' => 'string', 'description' => 'With `git`: the repository\'s URL.'],
                    'token' => ['type' => 'string', 'description' => 'With `git`: an access token for a private HTTPS repository.'],
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'With `git`: the branch.'],
                    'env_vars' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Environment variables, name to value.'],
                    'remote_filepath' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'With `files`: the archives project_files_upload answered.'],
                    'shared_access' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email addresses to share the new project with.'],
                ],
                'required' => ['service_id', 'source_type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
