<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `panel_edition_get`: the panel's edition, the editions it may switch to and
 * the last switch.
 */
final class PanelEditionGetTool extends RouteTool
{
    public const string NAME = 'panel_edition_get';

    public const string ROUTE = 'community.panel_edition.show';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the panel\'s edition',
            'description' => 'Read the edition this panel runs, the editions it can switch to, whether its Engine can switch it, and how the last switch went.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
