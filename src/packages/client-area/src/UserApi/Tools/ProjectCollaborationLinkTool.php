<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_collaboration_link`: the address of a project's collaboration
 * board.
 */
final class ProjectCollaborationLinkTool extends RouteTool
{
    public const string NAME = 'project_collaboration_link';

    public const string ROUTE = 'client-area.projects.collaboration_link';

    public const string TOOLSET = 'collaboration';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s collaboration link',
            'description' => 'Read the address of a project\'s collaboration board, where reviewers comment on the site.',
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
