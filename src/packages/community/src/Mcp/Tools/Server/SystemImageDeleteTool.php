<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_delete`: the Engine's
 * `DELETE /system/images/{id}`, on the panel's own server.
 */
final class SystemImageDeleteTool extends AccountEngineTool
{
    public const string NAME = 'system_image_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/images/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove an operator base image',
            'description' => 'Removes an operator base image from this host\'s cache registry and forgets it, as a task. A new build FROM it fails afterwards. Refused 403 for a project-scoped token. The registry entry is gone and is not kept; this cannot be undone. Ask the operator to confirm first.',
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
