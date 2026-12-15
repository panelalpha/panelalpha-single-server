<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_limits_set`: a project's resource limits, set as the Client Area's
 * Limits page sets them.
 */
final class ProjectLimitsSetTool extends RouteTool
{
    public const string NAME = 'project_limits_set';

    public const string ROUTE = 'client-area.projects.limits.update';

    public const string TOOLSET = 'limits';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a project\'s limits',
            'description' => 'Set all of a project\'s resource limits at once (project_get answers the current ones).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'memory_limit' => ['type' => 'integer', 'minimum' => 6, 'description' => 'Memory, in MB, at least 6.'],
                    'cpu_limit' => ['type' => 'number', 'description' => 'CPU cores, for example `0.5`; -1 for unlimited.'],
                    'disk_space_limit' => ['type' => 'integer', 'description' => 'Disk space, in MB; -1 for unlimited.'],
                    'inodes_limit' => ['type' => 'integer', 'description' => 'Files and directories; -1 for unlimited.'],
                    'device_read_bps' => ['type' => 'integer', 'description' => 'Disk read speed, in bytes a second; -1 for unlimited.'],
                    'device_write_bps' => ['type' => 'integer', 'description' => 'Disk write speed, in bytes a second; -1 for unlimited.'],
                ],
                'required' => ['name', 'memory_limit', 'cpu_limit', 'disk_space_limit', 'inodes_limit', 'device_read_bps', 'device_write_bps'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
