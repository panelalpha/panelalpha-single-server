<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_deploy_key_create`: an SSH deploy key for a project's repository.
 */
final class GitDeployKeyCreateTool extends RouteTool
{
    public const string NAME = 'git_deploy_key_create';

    public const string ROUTE = 'client-area.projects.git.deploy_key';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a deploy key',
            'description' => 'Make (or read) the SSH key the server reads a private repository with; answers the public key to add to the repository.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s SSH URL.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
