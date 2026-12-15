<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_revert`: a project's files reverted to a commit.
 */
final class GitRevertTool extends RouteTool
{
    public const string NAME = 'git_revert';

    public const string ROUTE = 'client-area.projects.git.revert';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Revert to a commit',
            'description' => 'Revert the files on the server to a commit (the last one when none is passed).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'ref' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The commit, as git_commits answers it.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
