<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `push_to_staging_preview`: what pushing a live project to its staging copy
 * would change.
 */
final class PushToStagingPreviewTool extends RouteTool
{
    public const string NAME = 'push_to_staging_preview';

    public const string ROUTE = 'client-area.projects.staging.push_to_staging.show';

    public const string TOOLSET = 'push-to-staging';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Preview a push to staging',
            'description' => 'Read what pushing a live project to its staging copy would change. Call it on the live project.',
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
