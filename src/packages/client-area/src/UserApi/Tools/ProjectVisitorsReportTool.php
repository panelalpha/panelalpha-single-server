<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_visitors_report`: a project's visitors over a period.
 */
final class ProjectVisitorsReportTool extends RouteTool
{
    public const string NAME = 'project_visitors_report';

    public const string ROUTE = 'client-area.projects.reporting.visitors';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Report a project\'s visitors',
            'description' => 'Report a project\'s visits and visitors over the last week, month or year.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'period' => ['type' => 'string', 'enum' => ['last-week', 'last-month', 'last-year'], 'description' => 'The period the report covers.'],
                ],
                'required' => ['name', 'period'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
