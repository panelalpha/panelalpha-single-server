<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_create`: a user added to a WordPress site.
 */
final class WpUserCreateTool extends RouteTool
{
    public const string NAME = 'wp_user_create';

    public const string ROUTE = 'client-area.projects.wordpress.users.store';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a WordPress user',
            'description' => 'Add a user to a WordPress site.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'username' => ['type' => 'string', 'description' => 'The username.'],
                    'email' => ['type' => 'string', 'description' => 'The email address.'],
                    'display_name' => ['type' => 'string', 'description' => 'The name the site shows.'],
                    'password' => ['type' => 'string', 'description' => 'The password.'],
                    'role' => ['type' => 'string', 'enum' => ['administrator', 'editor', 'author', 'contributor', 'subscriber'], 'description' => 'The user\'s role.'],
                    'send_email' => ['type' => 'boolean', 'description' => 'True to email the user their account.'],
                ],
                'required' => ['name', 'username', 'email', 'display_name', 'password', 'role'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
