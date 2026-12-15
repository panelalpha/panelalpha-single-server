<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_unassign`: the Engine's
 * `POST /ip/unassign`, on the panel's own server.
 */
final class IpUnassignTool extends AccountEngineTool
{
    public const string NAME = 'ip_unassign';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/ip/unassign';

    public const array BODY = [
        'ip_subnet_id' => 'ip_subnet_id',
        'ip_address' => 'ip_address',
        'user_id' => 'user_id',
        'username' => 'name',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Unassign an IP address from a project',
            'description' => 'Unassign an IP address from a project.',
            'inputSchema' => self::input([
                'ip_subnet_id' => [
                    'type' => 'integer',
                ],
                'ip_address' => [
                    'description' => 'Example: 192.168.1.10.',
                    'type' => 'string',
                ],
                'user_id' => [
                    'description' => 'Identify the project by id; one of user_id or username is required.',
                    'type' => 'integer',
                ],
                'name' => [
                    'description' => 'Identify the project by name; one of user_id or username is required.',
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
