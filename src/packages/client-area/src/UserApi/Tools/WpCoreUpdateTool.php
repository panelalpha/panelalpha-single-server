<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_core_update`: a WordPress project updated to a new WordPress
 * version.
 */
final class WpCoreUpdateTool extends RouteTool
{
    public const string NAME = 'wp_core_update';

    public const string ROUTE = 'client-area.projects.wordpress.core.update';

    public const string TOOLSET = 'wp-core';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update WordPress',
            'description' => 'Update a project\'s WordPress to a version wp_update_list offers, with a backup first when asked.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'version' => ['type' => 'string', 'maxLength' => 32, 'description' => 'The version, for example `6.6.2`.'],
                    'create_backup' => ['type' => 'boolean', 'description' => 'True to take a backup first.'],
                ],
                'required' => ['name', 'version'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
