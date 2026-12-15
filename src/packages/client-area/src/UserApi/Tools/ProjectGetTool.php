<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_get`: one project as the Client Area's project page shows it.
 */
final class ProjectGetTool extends RouteTool
{
    public const string NAME = 'project_get';

    public const string ROUTE = 'client-area.projects.show';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project',
            'description' => 'Read one project as its page shows it: domain, status, type, usage and limits, and for a deployed or WordPress project its source, versions and backups.',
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
