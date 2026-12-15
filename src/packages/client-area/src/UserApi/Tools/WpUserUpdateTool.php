<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_update`: a user of a WordPress site, changed.
 */
final class WpUserUpdateTool extends RouteTool
{
    public const string NAME = 'wp_user_update';

    public const string ROUTE = 'client-area.projects.wordpress.users.update';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a WordPress user',
            'description' => 'Change a WordPress user\'s email, name and role, and their password when one is passed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user_id' => ['type' => 'string', 'description' => 'The user\'s id, as wp_user_list answers it.'],
                    'email' => ['type' => 'string', 'description' => 'The email address.'],
                    'display_name' => ['type' => 'string', 'description' => 'The name the site shows.'],
                    'role' => ['type' => 'string', 'enum' => ['administrator', 'editor', 'author', 'contributor', 'subscriber'], 'description' => 'The user\'s role.'],
                    'password' => ['type' => 'string', 'maxLength' => 255, 'description' => 'A new password.'],
                ],
                'required' => ['name', 'user_id', 'email', 'display_name', 'role'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
