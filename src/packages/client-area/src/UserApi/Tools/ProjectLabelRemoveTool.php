<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_label_remove`: a label taken off a project.
 */
final class ProjectLabelRemoveTool extends RouteTool
{
    public const string NAME = 'project_label_remove';

    public const string ROUTE = 'client-area.projects.labels.unassign';

    public const string TOOLSET = 'labels';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    /** A removing DELETE like every other: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Unlabel a project',
            'description' => 'Take a label off a project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The label\'s title.'],
                ],
                'required' => ['name', 'title'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
