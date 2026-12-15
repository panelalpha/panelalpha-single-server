<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_privileges_get`: what one of a project's MySQL users may do in one
 * of its databases.
 */
final class MysqlPrivilegesGetTool extends RouteTool
{
    public const string NAME = 'mysql_privileges_get';

    public const string ROUTE = 'client-area.hosting.mysql.privileges.show';

    public const string TOOLSET = 'mysqlprivileges';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a database user\'s privileges',
            'description' => 'Read the privileges one of a project\'s MySQL users has in one of its databases.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The MySQL user\'s name, as mysql_user_list answers it.'],
                    'database' => ['type' => 'string', 'description' => 'The database\'s name, as mysql_database_list answers it.'],
                ],
                'required' => ['name', 'user', 'database'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
