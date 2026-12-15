<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `mysql_user_get`: get a MySQL user, the Engine's
 * `GET /projects/{username}/mysql/users/{dbuser}`.
 */
final class MysqlUserGetTool extends EngineTool
{
    public const string NAME = 'mysql_user_get';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/mysql/users/{dbuser}';

    public const array PATH = [
        'dbuser' => 'dbuser',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a MySQL user',
            'description' => 'Get a MySQL user',
            'inputSchema' => self::input([
                'dbuser' => [
                    'type' => 'string',
                ],
            ], [
                'dbuser',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
