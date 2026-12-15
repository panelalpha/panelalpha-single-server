<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_webserver_config_set`: the Engine's
 * `PUT /system/webserver-config`, on the panel's own server.
 */
final class SystemWebserverConfigSetTool extends AccountEngineTool
{
    public const string NAME = 'system_webserver_config_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/webserver-config';

    public const array BODY = [
        'serial_number' => 'serial_number',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update webserver configuration',
            'description' => 'LiteSpeed only; answers 422 on nginx-proxy and OpenLiteSpeed.',
            'inputSchema' => self::input([
                'serial_number' => [
                    'type' => 'string',
                ],
            ], [
                'serial_number',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
