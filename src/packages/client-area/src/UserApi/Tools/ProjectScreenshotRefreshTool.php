<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_screenshot_refresh`: a project's screenshot taken again, in the
 * background ({@see ProjectScreenshotRefreshStatusTool} reports the outcome).
 */
final class ProjectScreenshotRefreshTool extends RouteTool
{
    public const string NAME = 'project_screenshot_refresh';

    public const string ROUTE = 'client-area.projects.refresh_thumbnail';

    public const string TOOLSET = 'thumbnail';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Refresh a project\'s screenshot',
            'description' => 'Take a project\'s screenshot again. It runs in the background (up to a few minutes): '
                .'the answer is status pending; check it with project_screenshot_refresh_status.',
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
