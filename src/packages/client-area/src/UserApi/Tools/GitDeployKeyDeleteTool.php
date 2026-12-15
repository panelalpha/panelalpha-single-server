<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_deploy_key_delete`: the SSH deploy key of a project, removed.
 */
final class GitDeployKeyDeleteTool extends RouteTool
{
    public const string NAME = 'git_deploy_key_delete';

    public const string ROUTE = 'client-area.projects.git.deploy_key_delete';

    public const string TOOLSET = 'git';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a deploy key',
            'description' => 'Remove the SSH key the server reads a project\'s repository with.',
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
