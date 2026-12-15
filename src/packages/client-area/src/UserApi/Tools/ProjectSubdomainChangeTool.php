<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_subdomain_change`: a project's main domain changed to a subdomain
 * the panel offers.
 */
final class ProjectSubdomainChangeTool extends RouteTool
{
    public const string NAME = 'project_subdomain_change';

    public const string ROUTE = 'client-area.projects.change_domain.subdomain';

    public const string TOOLSET = 'change-domain';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Move a project to a subdomain',
            'description' => 'Change a project\'s main domain to `subdomain`.`domain`, one of the domains project_domain_change_options offers.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'subdomain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The part before the domain.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The offered domain.'],
                ],
                'required' => ['name', 'subdomain', 'domain'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
