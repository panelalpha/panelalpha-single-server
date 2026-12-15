<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_config_create`: a constant or variable added to a WordPress
 * project's wp-config.php.
 */
final class WpConfigCreateTool extends RouteTool
{
    public const string NAME = 'wp_config_create';

    public const string ROUTE = 'client-area.projects.wordpress.config.store';

    public const string TOOLSET = 'wp';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FIELDS = ['name' => 'config_name'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a wp-config.php setting',
            'description' => 'Add a constant or variable to a WordPress project\'s wp-config.php.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'config_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Its name, a PHP identifier.'],
                    'value' => ['type' => 'string', 'description' => 'Its value, for example `256M`.'],
                    'type' => ['type' => 'string', 'enum' => ['constant', 'variable'], 'description' => '`constant` for a define(), `variable` for a $variable.'],
                ],
                'required' => ['name', 'config_name', 'value', 'type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
