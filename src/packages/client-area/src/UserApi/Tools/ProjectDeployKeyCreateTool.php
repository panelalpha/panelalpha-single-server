<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_deploy_key_create`: a new project for a private SSH repository,
 * with the deploy key to add to it.
 */
final class ProjectDeployKeyCreateTool extends RouteTool
{
    public const string NAME = 'project_deploy_key_create';

    public const string ROUTE = 'client-area.projects.deploy_key';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a deploy key for a new project',
            'description' => 'Start a new project for a private repository reached over SSH: answers the project and the public key to add to the repository as a deploy key, before project_deploy.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain_id' => ['type' => 'integer', 'description' => 'The project the domain step made, as service_domain_create answers it (`id`).'],
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s SSH URL.'],
                    'shared_access' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email addresses to share the new project with.'],
                ],
                'required' => ['service_id', 'repo_url'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
