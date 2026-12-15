<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `import_retry`: a failed import tried again.
 */
final class ImportRetryTool extends RouteTool
{
    public const string NAME = 'import_retry';

    public const string ROUTE = 'client-area.projects.import.quick_retry';

    public const string TOOLSET = 'deploys';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Retry an import',
            'description' => 'Try a project\'s failed WordPress import again.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
