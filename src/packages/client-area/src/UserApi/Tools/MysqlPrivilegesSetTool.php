<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_privileges_set`: what one of a project's MySQL users may do in one
 * of its databases, set as the Client Area's Databases page sets it.
 */
final class MysqlPrivilegesSetTool extends RouteTool
{
    public const string NAME = 'mysql_privileges_set';

    public const string ROUTE = 'client-area.hosting.mysql.privileges.update';

    public const string TOOLSET = 'mysqlprivileges';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Grant a database user privileges',
            'description' => 'Grant one of a project\'s MySQL users privileges in one of its databases; they replace the ones it had there.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The MySQL user\'s name, as mysql_user_list answers it.'],
                    'database' => ['type' => 'string', 'description' => 'The database\'s name, as mysql_database_list answers it.'],
                    'privileges' => ['type' => 'string', 'description' => 'The privileges, comma-separated, for example `SELECT,INSERT,UPDATE`, or `ALL PRIVILEGES`.'],
                ],
                'required' => ['name', 'user', 'database', 'privileges'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
