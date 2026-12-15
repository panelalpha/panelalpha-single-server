<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_assigned_list`: the Engine's
 * `GET /ip/assigned`, on the panel's own server.
 */
final class IpAssignedListTool extends AccountEngineTool
{
    public const string NAME = 'ip_assigned_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/ip/assigned';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List assigned IP addresses',
            'description' => 'List assigned IP addresses.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
