<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_overlay_set`: the Engine's
 * `PUT /system/overlay`, on the panel's own server.
 */
final class SystemOverlaySetTool extends AccountEngineTool
{
    public const string NAME = 'system_overlay_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/overlay';

    public const array BODY = [
        'html' => 'html',
        'position' => 'position',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the global overlay',
            'description' => 'Sets an HTML overlay (a banner, a script) that the host proxy writes into every HTML page of every project, before </body> or </head>. Projects can hide it.',
            'inputSchema' => self::input([
                'html' => [
                    'description' => 'The HTML written into every HTML page.',
                    'type' => 'string',
                ],
                'position' => [
                    'description' => 'Defaults to body_end. One of: body_end, head_end.',
                    'type' => 'string',
                ],
            ], [
                'html',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
