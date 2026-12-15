<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_delete`: the Engine's
 * `DELETE /wordpress/migrations/{id}`, on the panel's own server.
 */
final class WordpressMigrationDeleteTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_delete';

    public const string TOOLSET = 'server';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/wordpress/migrations/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a finished WordPress migration record',
            'description' => 'Removes the record of a completed, failed or cancelled migration. Only the record goes: a completed import\'s site stays, and a failed one\'s project and plugins stay too, so cancel a failed migration first to remove them. 409 while it is pending, running or cancelling. The record goes and is not kept; this cannot be undone. Ask the operator to confirm first.',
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
