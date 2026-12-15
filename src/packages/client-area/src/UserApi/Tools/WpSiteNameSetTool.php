<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_site_name_set`: the title of a WordPress site.
 */
final class WpSiteNameSetTool extends RouteTool
{
    public const string NAME = 'wp_site_name_set';

    public const string ROUTE = 'client-area.projects.wordpress.site_name';

    public const string TOOLSET = 'wp-site-name';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array FIELDS = ['name' => 'site_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rename a WordPress site',
            'description' => 'Change a WordPress site\'s title.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'site_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The new title.'],
                ],
                'required' => ['name', 'site_name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
