<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_config_set`: a constant or variable of a WordPress project's wp-
 * config.php, changed.
 */
final class WpConfigSetTool extends RouteTool
{
    public const string NAME = 'wp_config_set';

    public const string ROUTE = 'client-area.projects.wordpress.config.update';

    public const string TOOLSET = 'wp';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['name' => 'config_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a wp-config.php setting',
            'description' => 'Change a constant or variable in a WordPress project\'s wp-config.php.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'config_name' => ['type' => 'string', 'description' => 'The constant or variable, as wp_config_list answers it, for example `WP_MEMORY_LIMIT`.'],
                    'value' => ['type' => 'string', 'description' => 'Its value, for example `256M`.'],
                    'type' => ['type' => 'string', 'enum' => ['constant', 'variable'], 'description' => '`constant` for a define(), `variable` for a $variable.'],
                ],
                'required' => ['name', 'config_name', 'value', 'type'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
