<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `ip_subnet_delete`: the Engine's
 * `DELETE /ip/subnets/{id}`, on the panel's own server.
 */
final class IpSubnetDeleteTool extends AccountEngineTool
{
    public const string NAME = 'ip_subnet_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/ip/subnets/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an IP subnet',
            'description' => 'The subnet goes from the engine\'s address management and is not kept; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
