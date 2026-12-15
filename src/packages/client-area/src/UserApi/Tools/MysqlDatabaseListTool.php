<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_database_list`: a project's MySQL databases, as the Client Area's
 * Databases page lists them.
 */
final class MysqlDatabaseListTool extends RouteTool
{
    public const string NAME = 'mysql_database_list';

    public const string ROUTE = 'client-area.hosting.mysql.databases.index';

    public const string TOOLSET = 'mysqldatabases';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s databases',
            'description' => 'List a project\'s MySQL databases, with their size and the users that can use them.',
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
