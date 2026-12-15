<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_drift_ignore`: the server copy's drift from the repository, ignored.
 */
final class GitDriftIgnoreTool extends RouteTool
{
    public const string NAME = 'git_drift_ignore';

    public const string ROUTE = 'client-area.projects.git.drift_ignore';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Ignore drift',
            'description' => 'Stop warning that the files on the server differ from the repository, until they change again.',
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
