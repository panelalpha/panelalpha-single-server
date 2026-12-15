<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `git_repair`: a project's broken checkout repaired.
 */
final class GitRepairTool extends RouteTool
{
    public const string NAME = 'git_repair';

    public const string ROUTE = 'client-area.projects.git.repair';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Repair a checkout',
            'description' => 'Repair a project\'s git checkout when the repository on the server is broken.',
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
