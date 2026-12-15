<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_user_list`: a project's MySQL users, as the Client Area's Databases
 * page lists them.
 */
final class MysqlUserListTool extends RouteTool
{
    public const string NAME = 'mysql_user_list';

    public const string ROUTE = 'client-area.hosting.mysql.users.index';

    public const string TOOLSET = 'mysqlusers';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s database users',
            'description' => 'List a project\'s MySQL users and the databases each can use.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
