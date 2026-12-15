<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_domain_create`: a new project on a service, created as the
 * wizard's domain step creates it. `name` is always a project's username, so
 * the site name is `site_name`.
 */
final class ServiceDomainCreateTool extends RouteTool
{
    public const string NAME = 'service_domain_create';

    public const string ROUTE = 'client-area.hosting.services.domains.store';

    public const string TOOLSET = 'services';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const string SUMMARY = 'Create a project on one of your services';

    public const bool LISTED = true;

    public const array PARAMETERS = ['service' => 'service_id'];

    public const array FIELDS = ['name' => 'site_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create a project',
            'description' => 'Create a project on one of your services (service_list), with its domain or a generated one, within the plan\'s project types and limits: a PHP project, or with `source_type` a container project for git or files. Answers its `username` (pass it as `name` to the other tools) and its `id`, the `domain_id` that project_deploy, project_deploy_key_create, wp_install and import_start finish it with. To create a project from a git repository in one step, call project_deploy without `domain_id`.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain; leave it out for a generated one where the service\'s plan generates one (a plan that asks for the domain refuses the call without it).'],
                    'site_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'A name for the site.'],
                    'username' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The project\'s username, when the service lets you choose it.'],
                    'source_type' => ['type' => 'string', 'enum' => ['git', 'files'], 'description' => 'For a deployed project: where its code comes from. Leave it out for WordPress.'],
                    'repo_url' => ['type' => 'string', 'description' => 'With `git`: the repository\'s URL.'],
                    'token' => ['type' => 'string', 'description' => 'With `git`: an access token for a private HTTPS repository.'],
                    'branch' => ['type' => 'string', 'description' => 'With `git`: the branch.'],
                ],
                'required' => ['service_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
