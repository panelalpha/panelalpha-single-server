<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_settings_set`: the panel's name, language and date format, changed.
 */
final class ServerSettingsSetTool extends RouteTool
{
    public const string NAME = 'server_settings_set';

    public const string ROUTE = 'community.settings.update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public const array FIELDS = ['name' => 'panel_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the panel\'s settings',
            'description' => 'Change the panel\'s name, default language and date format, and the sites\' base domain when passed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'panel_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The panel\'s name.'],
                    'default_language' => ['type' => 'string', 'description' => 'The default language, for example `en`.'],
                    'default_date_format' => ['type' => 'string', 'description' => 'The default date format, as server_settings_get answers the choices.'],
                    'sites_base_domain' => ['type' => 'string', 'maxLength' => 253, 'description' => 'The domain new sites get a subdomain of; empty for none.'],
                ],
                'required' => ['panel_name', 'default_language', 'default_date_format'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
