<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_privileges_revoke`: every privilege of one of a project's MySQL
 * users in one of its databases, revoked.
 */
final class MysqlPrivilegesRevokeTool extends RouteTool
{
    public const string NAME = 'mysql_privileges_revoke';

    public const string ROUTE = 'client-area.hosting.mysql.privileges.destroy';

    public const string TOOLSET = 'mysqlprivileges';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Revoke a database user\'s privileges',
            'description' => 'Revoke every privilege one of a project\'s MySQL users has in one of its databases.',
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
