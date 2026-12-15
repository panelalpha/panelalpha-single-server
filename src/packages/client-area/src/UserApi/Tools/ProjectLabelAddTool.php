<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_label_add`: a label put on a project.
 */
final class ProjectLabelAddTool extends RouteTool
{
    public const string NAME = 'project_label_add';

    public const string ROUTE = 'client-area.projects.labels.assign';

    public const string TOOLSET = 'labels';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Label a project',
            'description' => 'Put one of your labels on a project (label_list answers them).',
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
