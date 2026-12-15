<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_push`: the server copy's changes pushed to the repository.
 */
final class GitPushTool extends RouteTool
{
    public const string NAME = 'git_push';

    public const string ROUTE = 'client-area.projects.git.push';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Push',
            'description' => 'Commit and push the changes made on the server to the project\'s branch; answers `nothing_to_push` when there were none.',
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
