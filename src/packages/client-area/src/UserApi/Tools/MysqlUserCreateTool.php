<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_user_create`: a MySQL user on a project, as the Client Area's
 * Databases page adds one.
 */
final class MysqlUserCreateTool extends RouteTool
{
    public const string NAME = 'mysql_user_create';

    public const string ROUTE = 'client-area.hosting.mysql.users.store';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FIELDS = ['name' => 'user'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a database user',
            'description' => 'Add a MySQL user to a project; grant it a database with mysql_privileges_set. The server may put the project\'s prefix before the name.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'pattern' => '^[A-Za-z_-][A-Za-z0-9_-]*$', 'description' => 'The new user\'s name.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'Its password, at least 8 characters.'],
                ],
                'required' => ['name', 'user', 'password'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
