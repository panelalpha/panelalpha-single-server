<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_screenshot_refresh_status`: where a project's queued screenshot
 * refresh ({@see ProjectScreenshotRefreshTool}) stands.
 */
final class ProjectScreenshotRefreshStatusTool extends RouteTool
{
    public const string NAME = 'project_screenshot_refresh_status';

    public const string ROUTE = 'client-area.projects.refresh_thumbnail.status';

    public const string TOOLSET = 'thumbnail';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a project\'s screenshot refresh',
            'description' => 'Check the screenshot refresh project_screenshot_refresh queued: status pending while it runs, '
                .'then done (screenshot_time is the new picture\'s) or failed (with a message).',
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
