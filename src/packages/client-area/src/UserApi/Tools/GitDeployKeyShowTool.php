<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_deploy_key_show`: the SSH deploy key of a project.
 */
final class GitDeployKeyShowTool extends RouteTool
{
    public const string NAME = 'git_deploy_key_show';

    public const string ROUTE = 'client-area.projects.git.deploy_key_show';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s deploy key',
            'description' => 'Read the public SSH key the server reads a project\'s repository with; add it to the repository as a deploy key.',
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
