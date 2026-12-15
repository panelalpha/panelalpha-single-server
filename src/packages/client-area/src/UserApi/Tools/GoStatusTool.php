<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `go_status`: whether the panel reaches the app catalogue, and the plan it
 * has there.
 */
final class GoStatusTool extends RouteTool
{
    public const string NAME = 'go_status';

    public const string ROUTE = 'go.status';

    public const string TOOLSET = 'go';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the app catalogue status',
            'description' => 'Read whether the panel reaches the app catalogue (apps to deploy), and its plan there.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
