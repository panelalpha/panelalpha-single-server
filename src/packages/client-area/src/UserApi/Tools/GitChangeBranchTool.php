<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_change_branch`: the branch a project deploys.
 */
final class GitChangeBranchTool extends RouteTool
{
    public const string NAME = 'git_change_branch';

    public const string ROUTE = 'client-area.projects.git.change_branch';

    public const string TOOLSET = 'git';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a project\'s branch',
            'description' => 'Change the branch a project deploys.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch, as git_branches answers it.'],
                ],
                'required' => ['name', 'branch'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
