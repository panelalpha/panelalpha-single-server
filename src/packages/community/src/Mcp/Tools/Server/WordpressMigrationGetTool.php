<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_get`: the Engine's
 * `GET /wordpress/migrations/{id}`, on the panel's own server.
 */
final class WordpressMigrationGetTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/wordpress/migrations/{id}';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get WordPress migration status',
            'description' => 'Returns the migration steps and log. Never includes the password or migrator token. Status is pending, running, completed, failed, cancelling or cancelled. stale is true while a pending or running migration has not reported for 15 minutes: resume it. A step is only marked completed when it finishes, so a long step such as migrate_files can stay pending for a long time while the migration is still working: this is normal, keep polling. Treat the migration as failed only when status is failed (the failing step and message are in step_log). progress names the current step (step, step_index of step_count) and gives percent over the whole run, weighted setup 0-10, database 10-40, files 40-95 and finish 95-100; phase_percent is how far the current phase is. While the database or files transfer, item is the table or file being sent and message counts the chunks. updated_at is the run\'s heartbeat: a stale one while status is running means the run has stalled. warnings lists what the import noticed and went on with: plugin_unauthenticated means the source plugin is older than 1.2.0 and answers its transfer routes without a token, so anyone can copy the site while it is installed; the engine removes it as soon as the import ends, fails or is cancelled. plugin_version_unknown means wp-admin did not show the installed plugin\'s version, so the engine could not check it is the pinned release; if the import later fails with an undefined method or class, remove every wordpress-migrator and panelalpha-migrator copy from the source and run it again.',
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
