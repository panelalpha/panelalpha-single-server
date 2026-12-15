<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_cancel`: the Engine's
 * `POST /wordpress/migrations/{id}/cancel`, on the panel's own server.
 */
final class WordpressMigrationCancelTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_cancel';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/wordpress/migrations/{id}/cancel';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Cancel a WordPress migration and remove what it made',
            'description' => 'Sets status cancelling and queues the cancel; a running migration stops between steps and batches. The cancel removes the migrator plugin the Engine installed on the source, deletes the project the import created, or removes the imported files and database from an existing `project`, removes the preview tunnel and clears the stored password and tokens. It ends as cancelled. What could not be done on the source is noted in step_log; anything left on this engine keeps the migration cancelling, and cancelling it again retries. Allowed for pending, running, failed and cancelling migrations; 409 for completed or cancelled ones.',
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
