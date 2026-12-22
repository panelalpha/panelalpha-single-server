<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_staging`: a staging copy of a project, as the Client Area's Create
 * Staging does.
 */
final class ProjectStagingTool extends RouteTool
{
    public const string NAME = 'project_staging';

    public const string ROUTE = 'client-area.projects.staging.store';

    public const string TOOLSET = 'staging';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a staging copy',
            'description' => 'Make a staging copy of a project, with its files and database, on a domain or directory of its own.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'protocol' => ['type' => 'string', 'enum' => ['https://', 'http://'], 'description' => 'The staging site\'s protocol.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain the staging copy runs on; leave it out for the default. Required when the plan puts staging copies on a fixed domain: a name below that domain.'],
                    'dir' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'A directory under that domain: letters, digits, `_` and `-`.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
