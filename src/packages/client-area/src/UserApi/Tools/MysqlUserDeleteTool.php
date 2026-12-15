<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_user_delete`: one of a project's MySQL users, deleted as the Client
 * Area's Databases page deletes it.
 */
final class MysqlUserDeleteTool extends RouteTool
{
    public const string NAME = 'mysql_user_delete';

    public const string ROUTE = 'client-area.hosting.mysql.users.destroy';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['name' => 'user'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a database user',
            'description' => 'Delete one of a project\'s MySQL users. Its databases stay.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The MySQL user\'s name, as mysql_user_list answers it.'],
                ],
                'required' => ['name', 'user'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
