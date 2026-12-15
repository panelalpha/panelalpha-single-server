<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_indexing_set`: a WordPress project's whether search engines may
 * index the site, turned on or off.
 */
final class WpIndexingSetTool extends RouteTool
{
    public const string NAME = 'wp_indexing_set';

    public const string ROUTE = 'client-area.projects.wordpress.indexing.update';

    public const string TOOLSET = 'wp-indexing';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn search engine indexing on or off',
            'description' => 'Turn a WordPress project\'s whether search engines may index the site on or off.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'status' => ['type' => 'boolean', 'description' => 'True to turn it on, false to turn it off.'],
                ],
                'required' => ['name', 'status'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
