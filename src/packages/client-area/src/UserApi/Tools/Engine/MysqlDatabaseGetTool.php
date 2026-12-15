<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `mysql_database_get`: get a MySQL database, the Engine's
 * `GET /projects/{username}/mysql/databases/{dbname}`.
 */
final class MysqlDatabaseGetTool extends EngineTool
{
    public const string NAME = 'mysql_database_get';

    public const string TOOLSET = 'mysqldatabases';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/mysql/databases/{dbname}';

    public const array PATH = [
        'dbname' => 'dbname',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a MySQL database',
            'description' => 'Get a MySQL database',
            'inputSchema' => self::input([
                'dbname' => [
                    'type' => 'string',
                ],
            ], [
                'dbname',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
