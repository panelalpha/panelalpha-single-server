<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_subnet_create`: the Engine's
 * `POST /ip/subnets`, on the panel's own server.
 */
final class IpSubnetCreateTool extends AccountEngineTool
{
    public const string NAME = 'ip_subnet_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/ip/subnets';

    public const array BODY = [
        'ip' => 'ip',
        'mask' => 'mask',
        'is_shared' => 'is_shared',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an IP subnet',
            'description' => 'Add an IP subnet.',
            'inputSchema' => self::input([
                'ip' => [
                    'description' => 'Example: 192.168.1.0.',
                    'type' => 'string',
                ],
                'mask' => [
                    'type' => 'integer',
                ],
                'is_shared' => [
                    'type' => 'boolean',
                ],
            ], [
                'ip',
                'mask',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
