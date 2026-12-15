<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `upload_get`: the Engine's
 * `GET /uploads/{id}`, on the panel's own server.
 */
final class UploadGetTool extends AccountEngineTool
{
    public const string NAME = 'upload_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/uploads/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get an upload',
            'description' => 'An upload\'s file name, size, the project that claimed it (null until a create names it) and when it expires. 404 once a create has moved it into its project, or after it expired.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'string',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
