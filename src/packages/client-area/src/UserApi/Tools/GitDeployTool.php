<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_deploy`: a project's repository deployed from a branch, as the Client
 * Area's first deploy does.
 */
final class GitDeployTool extends RouteTool
{
    public const string NAME = 'git_deploy';

    public const string ROUTE = 'client-area.projects.git.deploy';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Deploy a branch',
            'description' => 'Deploy a project from a branch of its repository, with environment variables for the first deploy.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch, as git_branches answers it.'],
                    'env_vars' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Environment variables, name to value.'],
                ],
                'required' => ['name', 'branch'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
