<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `upload_delete`: the Engine's
 * `DELETE /uploads/{id}`, on the panel's own server.
 */
final class UploadDeleteTool extends AccountEngineTool
{
    public const string NAME = 'upload_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/uploads/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an upload',
            'description' => 'Removes an upload no create has claimed. 409 when a create already claimed it: its deploy moves the file into the project. The uploaded file and its record go for good and the engine keeps no copy; this cannot be undone. Ask the operator to confirm first.',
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
