<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `deploy_log_get`: one of a project's deploys with its whole log.
 */
final class DeployLogGetTool extends RouteTool
{
    public const string NAME = 'deploy_log_get';

    public const string ROUTE = 'client-area.projects.deploy_logs.show';

    public const string TOOLSET = 'deploy-log';

    public const array PARAMETERS = ['logId' => 'log_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a deploy',
            'description' => 'Read one of a project\'s deploys with its whole log.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'log_id' => ['type' => 'string', 'description' => 'The deploy\'s id, as deploy_list answers it.'],
                ],
                'required' => ['name', 'log_id'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
