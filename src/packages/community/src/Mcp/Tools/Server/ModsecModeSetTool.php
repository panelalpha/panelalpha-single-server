<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_mode_set`: the Engine's
 * `PUT /modsec/mode`, on the panel's own server.
 */
final class ModsecModeSetTool extends AccountEngineTool
{
    public const string NAME = 'modsec_mode_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/modsec/mode';

    public const array BODY = [
        'mode' => 'mode',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set ModSecurity mode',
            'description' => 'Switching between on and detection_only reloads the webserver and every site keeps answering. Turning ModSecurity on from off, or off, restarts the webserver container that serves every site on the host, so they all stop answering for a few seconds.',
            'inputSchema' => self::input([
                'mode' => [
                    'description' => 'One of: on, off, detection_only.',
                    'type' => 'string',
                ],
            ], [
                'mode',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
