<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `mysql_database_delete`: one of a project's MySQL databases, deleted with
 * its data as the Client Area's Databases page deletes it.
 */
final class MysqlDatabaseDeleteTool extends RouteTool
{
    public const string NAME = 'mysql_database_delete';

    public const string ROUTE = 'client-area.hosting.mysql.databases.destroy';

    public const string TOOLSET = 'mysqldatabases';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['name' => 'database'];

    public const array ACKNOWLEDGEMENTS = ['confirm'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a database',
            'description' => 'Delete one of a project\'s MySQL databases and all its data. This cannot be undone.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'database' => ['type' => 'string', 'description' => 'The database\'s name, as mysql_database_list answers it.'],
                ],
                'required' => ['name', 'database'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    /**
     * The route asks for the confirmation the Client Area's dialog gives; the
     * call is it.
     */
    protected static function input(array $fields): array
    {
        return array_fill_keys(self::ACKNOWLEDGEMENTS, true);
    }
}
