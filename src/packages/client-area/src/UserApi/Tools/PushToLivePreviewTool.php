<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `push_to_live_preview`: what pushing a staging copy to its live project
 * would change.
 */
final class PushToLivePreviewTool extends RouteTool
{
    public const string NAME = 'push_to_live_preview';

    public const string ROUTE = 'client-area.projects.staging.push_to_live.show';

    public const string TOOLSET = 'push';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Preview a push to live',
            'description' => 'Read what pushing a staging copy to its live project would change: the tables that differ. Call it on the staging project.',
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
