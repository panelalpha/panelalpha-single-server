<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_password_reset`: a new password made for a user of a
 * WordPress site.
 */
final class WpUserPasswordResetTool extends RouteTool
{
    public const string NAME = 'wp_user_password_reset';

    public const string ROUTE = 'client-area.projects.wordpress.users.reset_password';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Reset a WordPress password',
            'description' => 'Make a new password for a WordPress user; answers it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user_id' => ['type' => 'string', 'description' => 'The user\'s id, as wp_user_list answers it.'],
                ],
                'required' => ['name', 'user_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
