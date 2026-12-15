<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_resume`: the Engine's
 * `POST /wordpress/migrations/{id}/resume`, on the panel's own server.
 */
final class WordpressMigrationResumeTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_resume';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/wordpress/migrations/{id}/resume';

    public const array BODY = [
        'password' => 'password',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Resume a failed or stalled WordPress migration',
            'description' => 'Re-queues a migration that is in status failed, or that is running or pending but stale (no heartbeat in progress.updated_at for 15 minutes, e.g. its worker died), and continues from the step that did not complete. Steps are safe to repeat: the project the import created is adopted, WordPress core and its database are not created twice. A migration that failed after its plugin reached the source has had the plugin removed there; resume installs it again and restarts the transfer. Rejects any other status with 409, including a running migration that is still reporting: wait for it. A migration that has had no activity for 7 days loses its stored password and tokens (step_log says secrets_expired): resume it with password again, otherwise 422. A transfer it left unfinished then starts again from install_destination_plugin.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'password' => [
                    'description' => 'The wp-admin password, required once it was cleared; replaces the stored one. Never returned.',
                    'type' => 'string',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
