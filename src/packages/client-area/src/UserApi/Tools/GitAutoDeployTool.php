<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_auto_deploy_set`: whether a push to a project's branch deploys it.
 */
final class GitAutoDeployTool extends RouteTool
{
    public const string NAME = 'git_auto_deploy_set';

    public const string ROUTE = 'client-area.projects.git.auto_deploy';

    public const string TOOLSET = 'git';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn auto-deploy on or off',
            'description' => 'Turn on or off deploying a project on every push to its branch.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'auto_deploy_enabled' => ['type' => 'boolean', 'description' => 'True to deploy on every push.'],
                ],
                'required' => ['name', 'auto_deploy_enabled'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
