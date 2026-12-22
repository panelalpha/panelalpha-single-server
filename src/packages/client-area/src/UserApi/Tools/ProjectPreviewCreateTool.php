<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_preview_create`: a temporary preview address for a project, as the
 * Client Area's Preview does.
 */
final class ProjectPreviewCreateTool extends RouteTool
{
    public const string NAME = 'project_preview_create';

    public const string ROUTE = 'client-area.projects.preview';

    public const string TOOLSET = 'tunnels';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    /**
     * The Preview route needs only the preview privilege, not the one that
     * lets a user add lasting tunnels.
     */
    public static function area(): string
    {
        return 'preview';
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a preview address',
            'description' => 'Make a temporary address that shows a project before its domain points here; answers it under `preview_site`.',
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
