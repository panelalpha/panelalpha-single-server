<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_health_check`: whether a container project's application
 * answers.
 */
final class AppHealthCheckTool extends RouteTool
{
    public const string NAME = 'app_health_check';

    public const string ROUTE = 'client-area.projects.app_health';

    public const string TOOLSET = 'usage';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a project\'s application',
            'description' => 'Check whether a container project\'s application answers, and how.',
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
