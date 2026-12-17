<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_bandwidth`: a project's bandwidth over a period.
 */
final class ProjectBandwidthTool extends RouteTool
{
    public const string NAME = 'project_bandwidth';

    public const string ROUTE = 'client-area.projects.reporting.bandwidth';

    public const string TOOLSET = 'bandwidth';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Report a project\'s bandwidth',
            'description' => 'Report the bandwidth a project used over the last week, month or year.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'period' => ['type' => 'string', 'enum' => ['last-week', 'last-month', 'last-year'], 'description' => 'The period the report covers.'],
                    'domain' => ['type' => 'string', 'description' => 'One of the project\'s domains: its transfer only. Without it, the whole project\'s.'],
                ],
                'required' => ['name', 'period'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
