<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Projects\RunningDatabaseImport;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `wp_database_import`: import a SQL file into the WordPress install database, the Engine's
 * `POST /projects/{username}/wp/database/import`.
 */
final class WpDatabaseImportTool extends EngineTool
{
    public const string NAME = 'wp_database_import';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    /** It throws away for good what it replaces or removes: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool CONFIRMS = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/database/import';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'file' => 'file',
        ...WordPressInstall::ARGUMENTS,
    ];

    protected function call(McpToolCall $call): NativeAnswer
    {
        return RunningDatabaseImport::during(self::project($call)->id, fn (): NativeAnswer => parent::call($call));
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Import a SQL file into the WordPress install database',
            'description' => 'Strips DEFINER clauses from the SQL file when needed, then runs `wp db import {file}` against the install\'s own database. A dump normally drops and recreates the tables it contains, so their current rows are lost and that cannot be undone: ask the operator to confirm first. Both steps run in one WP-CLI run, as the same user, and a file with DEFINER clauses that cannot be rewritten in place is not imported. Neither step loads WordPress, so an empty database or a broken plugin does not block the import. `file` stays inside the project: on PHP hosting in the project home, absolute or relative to it; on a project running in its own containers below /var/www/html, where the checkout is mounted, or relative to the WordPress directory. `..` is resolved first; any other path is a 422 on `file`. Optional `path` selects the install. On a project running in its own containers it runs in the first container with WordPress that also has the MySQL client, such as a wordpress:cli service. A statement MySQL rejects fails the import with 422, naming the first rejected lines, although WP-CLI itself reports success; the statements MySQL accepted stay in the database.',
            'inputSchema' => self::input([
                'file' => [
                    'description' => 'Source SQL file. On PHP hosting a path inside the project home, read as the file manager reads a path: absolute, or relative to the home; on a project running in its own containers a path below /var/www/html or relative to the WordPress directory. Example: /home/alice/example.test/public_html/backup.sql.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'file',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
