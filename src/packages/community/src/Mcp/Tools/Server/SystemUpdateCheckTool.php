<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_update_check`: the Engine's
 * `GET /system/update`, on the panel's own server.
 */
final class SystemUpdateCheckTool extends AccountEngineTool
{
    public const string NAME = 'system_update_check';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/system/update';

    public const array QUERY = [
        'refresh' => 'refresh',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check whether a newer engine release is available',
            'description' => 'Says whether a newer engine release is available: the running and the newest version, when the newest was published and its release notes, and what system_update would do (status update_available, up_to_date, older_available or unknown). Changes nothing. Cached up to an hour; refresh=1 checks again.',
            'inputSchema' => self::input([
                'refresh' => [
                    'description' => '1 asks the PanelAlpha Hub again instead of returning the kept answer',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
