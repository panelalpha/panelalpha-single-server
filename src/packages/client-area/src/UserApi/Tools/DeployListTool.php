<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `deploy_list`: a deployed project's deploys, as the Client Area's
 * Deploys page lists them.
 */
final class DeployListTool extends RouteTool
{
    public const string NAME = 'deploy_list';

    public const string ROUTE = 'client-area.projects.deploy_logs.index';

    public const string TOOLSET = 'deploy-log';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s deploys',
            'description' => 'List a git or files project\'s deploys, newest first, each with its id, status and commit.',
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
