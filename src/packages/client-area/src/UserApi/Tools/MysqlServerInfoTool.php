<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_server_info`: how to reach a project's MySQL server.
 */
final class MysqlServerInfoTool extends RouteTool
{
    public const string NAME = 'mysql_server_info';

    public const string ROUTE = 'client-area.hosting.mysql.server_info';

    public const string TOOLSET = 'mysqldatabases';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the MySQL server details',
            'description' => 'Read how to reach a project\'s MySQL server: its host, port and version.',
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
