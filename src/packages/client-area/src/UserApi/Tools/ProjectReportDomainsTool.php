<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_report_domains`: the domains a project's reports can be asked for.
 */
final class ProjectReportDomainsTool extends RouteTool
{
    public const string NAME = 'project_report_domains';

    public const string ROUTE = 'client-area.projects.reporting.domains';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s report domains',
            'description' => 'List the domains a project\'s visitor and bandwidth reports can be asked for, the project\'s own domain first.',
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
