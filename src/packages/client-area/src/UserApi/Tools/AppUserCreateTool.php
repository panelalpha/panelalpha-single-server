<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_user_create`: a user of a container project's application.
 */
final class AppUserCreateTool extends RouteTool
{
    public const string NAME = 'app_user_create';

    public const string ROUTE = 'client-area.projects.users.store';

    public const string TOOLSET = 'app-users';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an application user',
            'description' => 'Add a user to a container project\'s application.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'username' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The username.'],
                    'email' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The email address.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'The password, at least 8 characters.'],
                    'role' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The role, as app_role_list answers it.'],
                ],
                'required' => ['name', 'username', 'email', 'password', 'role'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
