<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `push_to_staging`: a live project pushed to its staging copy.
 */
final class PushToStagingTool extends RouteTool
{
    public const string NAME = 'push_to_staging';

    public const string ROUTE = 'client-area.projects.staging.push_to_staging';

    public const string TOOLSET = 'push-to-staging';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Push to staging',
            'description' => 'Push a live project\'s files and database to its staging copy. Call it on the live project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'overwrite_files' => ['type' => 'boolean', 'description' => 'True to copy the files over.'],
                    'push_db' => ['type' => 'boolean', 'description' => 'True to copy the database.'],
                    'structural_change_tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tables whose structure changed, as the preview names them. Each is replaced with the source\'s copy, rows included, as a changed-data table is. Leave both table lists out to copy the whole database; an empty list is refused.'],
                    'datachange_tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tables whose rows to copy, as the preview names them. Leave both table lists out to copy the whole database; an empty list is refused.'],
                ],
                'required' => ['name', 'overwrite_files', 'push_db'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
