<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_installation_get`: a WordPress project's installation details.
 */
final class WpInstallationGetTool extends RouteTool
{
    public const string NAME = 'wp_installation_get';

    public const string ROUTE = 'client-area.projects.wordpress.installation_details';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a WordPress installation',
            'description' => 'Read a WordPress project\'s installation: version, address, admin user, database and directory (no passwords).',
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
