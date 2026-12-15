<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_disconnect`: a project's repository disconnected; its files stay.
 */
final class GitDisconnectTool extends RouteTool
{
    public const string NAME = 'git_disconnect';

    public const string ROUTE = 'client-area.projects.git.disconnect';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Disconnect a repository',
            'description' => 'Disconnect a project\'s repository. The files on the server stay.',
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
