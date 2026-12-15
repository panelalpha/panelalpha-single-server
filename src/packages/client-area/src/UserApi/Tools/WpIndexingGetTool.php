<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_indexing_get`: a WordPress project's whether search engines may
 * index the site.
 */
final class WpIndexingGetTool extends RouteTool
{
    public const string NAME = 'wp_indexing_get';

    public const string ROUTE = 'client-area.projects.wordpress.indexing.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read search engine indexing',
            'description' => 'Read a WordPress project\'s whether search engines may index the site.',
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
