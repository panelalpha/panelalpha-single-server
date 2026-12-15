<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_settings_get`: the panel's name, language, date format and address.
 */
final class ServerSettingsGetTool extends RouteTool
{
    public const string NAME = 'server_settings_get';

    public const string ROUTE = 'community.settings.show';

    public const string TOOLSET = 'server';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the panel\'s settings',
            'description' => 'Read the panel\'s name, default language and date format, its address and the sites\' base domain.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
