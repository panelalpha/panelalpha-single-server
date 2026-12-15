<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_source_get`: what a container project was built from: stack,
 * database and last deploy.
 */
final class ProjectSourceGetTool extends RouteTool
{
    public const string NAME = 'project_source_get';

    public const string ROUTE = 'client-area.projects.source';

    public const string TOOLSET = 'source';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s source',
            'description' => 'Read what a container project was built from: its stack, database and last deploy.',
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
