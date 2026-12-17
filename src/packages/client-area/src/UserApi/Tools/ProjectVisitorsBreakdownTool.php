<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_visitors_breakdown`: a project's visits over a period, broken down
 * by page, country, referrer and more.
 */
final class ProjectVisitorsBreakdownTool extends RouteTool
{
    public const string NAME = 'project_visitors_breakdown';

    public const string ROUTE = 'client-area.projects.reporting.breakdown';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Break down a project\'s visits',
            'description' => 'Break down a project\'s visits over a period by page, country, continent, region, referrer, operating system or browser.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'type' => ['type' => 'string', 'enum' => ['visits-by-page', 'visits-by-country', 'visits-by-continent', 'visits-by-region', 'visits-by-referrer', 'visits-by-device-os', 'visits-by-device-browser'], 'description' => 'What to break the visits down by.'],
                    'period' => ['type' => 'string', 'enum' => ['last-week', 'last-month', 'last-year'], 'description' => 'The period the report covers.'],
                    'domain' => ['type' => 'string', 'description' => 'One of the project\'s domains. Without it, the project\'s own domain.'],
                ],
                'required' => ['name', 'type', 'period'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
