<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `staging_pre_check`: whether a project has the disk space for a staging
 * copy.
 */
final class StagingPreCheckTool extends RouteTool
{
    public const string NAME = 'staging_pre_check';

    public const string ROUTE = 'client-area.projects.staging.pre_check';

    public const string TOOLSET = 'staging';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check room for a staging copy',
            'description' => 'Check whether a project has the disk space a staging copy needs.',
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
