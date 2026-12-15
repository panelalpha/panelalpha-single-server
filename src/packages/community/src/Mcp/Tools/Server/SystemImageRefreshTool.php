<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_image_refresh`: the Engine's
 * `POST /system/images/{id}/refresh`, on the panel's own server.
 */
final class SystemImageRefreshTool extends AccountEngineTool
{
    public const string NAME = 'system_image_refresh';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/images/{id}/refresh';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Refresh an operator base image now',
            'description' => 'Re-pulls, rebuilds from upstream, or re-pushes an operator base image now, as a task; a failure keeps the previous copy. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
