<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_database_export`: export the WordPress install database to a file, the Engine's
 * `POST /projects/{username}/wp/database/export`.
 */
final class WpDatabaseExportTool extends EngineTool
{
    public const string NAME = 'wp_database_export';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/database/export';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'file' => 'file',
        'tables' => 'tables',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Export the WordPress install database to a file',
            'description' => 'Runs `wp db export {file}` against the install\'s own database (wp-config credentials and table prefix), not the engine MySQL account API. `file` stays inside the project: on PHP hosting in the project home, absolute or relative to it; on a project running in its own containers below /var/www/html, where the checkout is mounted, or relative to the WordPress directory. `..` is resolved first; any other path is a 422 on `file`. The dump is readable and writable by the user that writes it only (mode 0600), and a file already there is narrowed the same way first. Optional `path` selects the install. On a project running in its own containers it runs in the first container with WordPress that also has the MySQL client, such as a wordpress:cli service.',
            'inputSchema' => self::input([
                'file' => [
                    'description' => 'Destination SQL file. On PHP hosting a path in a folder below the top of the project home, which belongs to root, read as the file manager reads a path: absolute, or relative to the home; on a project running in its own containers a path below /var/www/html or relative to the WordPress directory. Prefer one outside the document root. Example: /home/alice/example.test/backup.sql.',
                    'type' => 'string',
                ],
                'tables' => [
                    'description' => 'Only these tables. Omitted: every table of the install. Example: ["wp_posts","wp_postmeta"].',
                    'type' => 'array',
                ],
                ...WordPressInstall::properties(),
            ], [
                'file',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
