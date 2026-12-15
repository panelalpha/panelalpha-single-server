<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `panel_upgrade_link`: the address where the Free panel is upgraded to a
 * paid plan.
 */
final class PanelUpgradeLinkTool extends RouteTool
{
    public const string NAME = 'panel_upgrade_link';

    public const string ROUTE = 'community.upgrade.start';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the upgrade link',
            'description' => 'Get the address where this Free panel is upgraded to a paid plan.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
