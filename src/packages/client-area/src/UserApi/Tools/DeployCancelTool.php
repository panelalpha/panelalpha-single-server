<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `deploy_cancel`: the deploy running on a project, cancelled.
 */
final class DeployCancelTool extends RouteTool
{
    public const string NAME = 'deploy_cancel';

    public const string ROUTE = 'client-area.projects.deploy_cancel';

    public const string TOOLSET = 'deploy-cancel';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Cancel a deploy',
            'description' => 'Cancel the deploy running on a project.',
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
