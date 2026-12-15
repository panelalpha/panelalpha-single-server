<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_install_retry`: a failed deploy of a project tried again.
 */
final class ProjectInstallRetryTool extends RouteTool
{
    public const string NAME = 'project_install_retry';

    public const string ROUTE = 'client-area.projects.retry_install';

    public const string TOOLSET = 'deploys';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Retry a failed deploy',
            'description' => 'Try a project\'s failed deploy again; answers the project to follow.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
