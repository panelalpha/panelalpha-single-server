<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_domain_change_options`: the domains a project's main domain can
 * change to.
 */
final class ProjectDomainOptionsTool extends RouteTool
{
    public const string NAME = 'project_domain_change_options';

    public const string ROUTE = 'client-area.projects.change_domain.options';

    public const string TOOLSET = 'change-domain';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s domain choices',
            'description' => 'List what a project\'s main domain can change to: domains of your own and the subdomains offered.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
