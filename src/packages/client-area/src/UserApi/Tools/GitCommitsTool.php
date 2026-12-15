<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_commits`: the latest commits of a branch of a project's repository.
 */
final class GitCommitsTool extends RouteTool
{
    public const string NAME = 'git_commits';

    public const string ROUTE = 'client-area.projects.git.commits';

    public const string TOOLSET = 'git';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s commits',
            'description' => 'List the latest commits of a branch (the project\'s own when none is passed).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'branch' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The branch, as git_branches answers it.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'How many, at most 200.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
