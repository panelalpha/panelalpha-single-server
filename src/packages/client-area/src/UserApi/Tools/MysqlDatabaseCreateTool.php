<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_database_create`: a MySQL database on a project, as the Client
 * Area's Databases page adds one.
 */
final class MysqlDatabaseCreateTool extends RouteTool
{
    public const string NAME = 'mysql_database_create';

    public const string ROUTE = 'client-area.hosting.mysql.databases.store';

    public const string TOOLSET = 'mysqldatabases';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FIELDS = ['name' => 'database'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a database',
            'description' => 'Add a MySQL database to a project. The server may put the project\'s prefix before the name.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'database' => ['type' => 'string', 'pattern' => '^[A-Za-z_-][A-Za-z0-9_-]*$', 'maxLength' => 64, 'description' => 'The new database\'s name.'],
                ],
                'required' => ['name', 'database'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
