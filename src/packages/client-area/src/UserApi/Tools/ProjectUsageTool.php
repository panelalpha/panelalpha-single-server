<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_usage`: a project's disk, database, bandwidth and file use against
 * its limits.
 */
final class ProjectUsageTool extends RouteTool
{
    public const string NAME = 'project_usage';

    public const string ROUTE = 'client-area.hosting.usage';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s usage',
            'description' => 'Read a project\'s disk, database, bandwidth and file use against its limits.',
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
