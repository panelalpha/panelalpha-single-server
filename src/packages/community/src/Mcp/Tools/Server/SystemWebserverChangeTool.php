<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_webserver_change`: the Engine's
 * `PUT /system/change-webserver`, on the panel's own server.
 */
final class SystemWebserverChangeTool extends AccountEngineTool
{
    public const string NAME = 'system_webserver_change';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/change-webserver';

    public const array BODY = [
        'new_webserver' => 'new_webserver',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change the active webserver',
            'description' => 'Change the active webserver.',
            'inputSchema' => self::input([
                'new_webserver' => [
                    'description' => 'Only nginx-proxy is accepted on this engine; every other webserver is temporarily refused. One of: nginx-proxy.',
                    'type' => 'string',
                ],
            ], [
                'new_webserver',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
