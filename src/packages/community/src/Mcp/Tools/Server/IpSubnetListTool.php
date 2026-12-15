<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_subnet_list`: the Engine's
 * `GET /ip/subnets`, on the panel's own server.
 */
final class IpSubnetListTool extends AccountEngineTool
{
    public const string NAME = 'ip_subnet_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/ip/subnets';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List IP subnets',
            'description' => 'List IP subnets.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
