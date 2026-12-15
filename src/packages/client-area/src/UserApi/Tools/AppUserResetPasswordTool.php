<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_user_reset_password`: a new password for a user of a container
 * project's application.
 */
final class AppUserResetPasswordTool extends RouteTool
{
    public const string NAME = 'app_user_reset_password';

    public const string ROUTE = 'client-area.projects.users.reset_password';

    public const string TOOLSET = 'app-users';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set an application user\'s password',
            'description' => 'Set a new password for a user of a container project\'s application.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user_id' => ['type' => 'string', 'description' => 'The user\'s id, as app_user_list answers it.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'The new password, at least 8 characters.'],
                ],
                'required' => ['name', 'user_id', 'password'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
