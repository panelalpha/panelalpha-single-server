<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_config_delete`: a constant or variable removed from a WordPress
 * project's wp-config.php.
 */
final class WpConfigDeleteTool extends RouteTool
{
    public const string NAME = 'wp_config_delete';

    public const string ROUTE = 'client-area.projects.wordpress.config.destroy';

    public const string TOOLSET = 'wp';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['name' => 'config_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a wp-config.php setting',
            'description' => 'Remove a constant or variable from a WordPress project\'s wp-config.php.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'config_name' => ['type' => 'string', 'description' => 'The constant or variable, as wp_config_list answers it, for example `WP_MEMORY_LIMIT`.'],
                    'type' => ['type' => 'string', 'enum' => ['constant', 'variable'], 'description' => '`constant` for a define(), `variable` for a $variable.'],
                ],
                'required' => ['name', 'config_name', 'type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
