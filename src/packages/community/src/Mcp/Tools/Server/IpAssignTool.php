<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_assign`: the Engine's
 * `POST /ip/assign`, on the panel's own server.
 */
final class IpAssignTool extends AccountEngineTool
{
    public const string NAME = 'ip_assign';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/ip/assign';

    public const array BODY = [
        'user_id' => 'user_id',
        'username' => 'name',
        'ip_subnet_id' => 'ip_subnet_id',
        'ip_address' => 'ip_address',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Assign an IP address to a project',
            'description' => 'Assign an IP address to a project.',
            'inputSchema' => self::input([
                'user_id' => [
                    'type' => 'integer',
                ],
                'name' => [
                    'type' => 'string',
                ],
                'ip_subnet_id' => [
                    'type' => 'integer',
                ],
                'ip_address' => [
                    'type' => 'string',
                ],
            ], [
                'ip_subnet_id',
                'ip_address',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
