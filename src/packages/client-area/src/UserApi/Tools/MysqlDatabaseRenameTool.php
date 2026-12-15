<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_database_rename`: one of a project's MySQL databases, renamed as the
 * Client Area's Databases page renames it.
 */
final class MysqlDatabaseRenameTool extends RouteTool
{
    public const string NAME = 'mysql_database_rename';

    public const string ROUTE = 'client-area.hosting.mysql.databases.rename';

    public const string TOOLSET = 'mysqldatabases';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['name' => 'database'];

    public const array FIELDS = ['name' => 'new_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rename a database',
            'description' => 'Rename one of a project\'s MySQL databases.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'database' => ['type' => 'string', 'description' => 'The database\'s name, as mysql_database_list answers it.'],
                    'new_name' => ['type' => 'string', 'pattern' => '^[A-Za-z_-][A-Za-z0-9_-]*$', 'maxLength' => 64, 'description' => 'Its new name.'],
                ],
                'required' => ['name', 'database', 'new_name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
