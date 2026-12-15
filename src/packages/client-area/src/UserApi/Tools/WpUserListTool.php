<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_list`: a WordPress site's users.
 */
final class WpUserListTool extends RouteTool
{
    public const string NAME = 'wp_user_list';

    public const string ROUTE = 'client-area.projects.wordpress.users.index';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List WordPress users',
            'description' => 'List a WordPress site\'s users, of one role when asked.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'role' => ['type' => 'string', 'description' => 'Only users of this role, for example `administrator`.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
