<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_user_update`: one of a project's MySQL users, renamed or given a new
 * password as the Client Area's Databases page does.
 */
final class MysqlUserUpdateTool extends RouteTool
{
    public const string NAME = 'mysql_user_update';

    public const string ROUTE = 'client-area.hosting.mysql.users.update';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['name' => 'user'];

    public const array FIELDS = ['name' => 'new_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a database user',
            'description' => 'Rename one of a project\'s MySQL users or set its password. Only the fields passed change.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The MySQL user\'s name, as mysql_user_list answers it.'],
                    'new_name' => ['type' => 'string', 'pattern' => '^[A-Za-z_-][A-Za-z0-9_-]*$', 'description' => 'Its new name.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'Its new password, at least 8 characters.'],
                ],
                'required' => ['name', 'user'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
