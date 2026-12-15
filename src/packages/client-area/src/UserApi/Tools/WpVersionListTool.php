<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_version_list`: the WordPress versions a new install can take.
 */
final class WpVersionListTool extends RouteTool
{
    public const string NAME = 'wp_version_list';

    public const string ROUTE = 'client-area.projects.wordpress_versions';

    public const string TOOLSET = 'projects';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List WordPress versions',
            'description' => 'List the WordPress versions wp_install can take, newest first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
