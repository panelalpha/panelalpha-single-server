<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_config_list`: the constants and variables of a WordPress
 * project's wp-config.php.
 */
final class WpConfigListTool extends RouteTool
{
    public const string NAME = 'wp_config_list';

    public const string ROUTE = 'client-area.projects.wordpress.config.index';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List wp-config.php settings',
            'description' => 'List the constants and variables set in a WordPress project\'s wp-config.php.',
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
