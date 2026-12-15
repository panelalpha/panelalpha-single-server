<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_webserver_password_reset`: the Engine's
 * `PUT /system/reset-webserver-panel-password`, on the panel's own server.
 */
final class SystemWebserverPasswordResetTool extends AccountEngineTool
{
    public const string NAME = 'system_webserver_password_reset';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/reset-webserver-panel-password';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Reset the webserver panel password',
            'description' => '(Open)LiteSpeed only; answers 422 on nginx-proxy.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
