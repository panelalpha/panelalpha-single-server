<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_exim_config_get`: the Engine's
 * `GET /system/exim-config`, on the panel's own server.
 */
final class SystemEximConfigGetTool extends AccountEngineTool
{
    public const string NAME = 'system_exim_config_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/exim-config';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get Exim mail server configuration',
            'description' => 'A stored password or API token (sendgrid_api_token, mailchannels_password, amazon_ses_smtp_password, smtp_password) is never returned: it is null, and `<field>_set` says whether one is stored. Sending this answer back to PUT keeps them; PUT `clear_secrets` clears one.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
