<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_domain_change`: a project's main domain changed to a domain of the
 * user's own.
 */
final class ProjectDomainChangeTool extends RouteTool
{
    public const string NAME = 'project_domain_change';

    public const string ROUTE = 'client-area.projects.change_domain.domain';

    public const string TOOLSET = 'change-domain';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a project\'s domain',
            'description' => 'Change a project\'s main domain to a domain of your own.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The new domain, for example `shop.example.com`.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
