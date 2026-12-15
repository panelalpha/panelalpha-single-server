<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_user_sso_create`: a one-time link that signs a user of a container
 * project's application in, as the Client Area's "Log in as" makes it.
 */
final class AppUserSsoCreateTool extends RouteTool
{
    public const string NAME = 'app_user_sso_create';

    public const string ROUTE = 'client-area.projects.users.sso_url';

    public const string TOOLSET = 'app-users';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make an application sign-in link',
            'description' => 'Make a one-time link that signs a user of a container project\'s application in. Answers `sso_url`; give it only to the person who should sign in.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user_id' => ['type' => 'string', 'description' => 'The user\'s id, as app_user_list answers it.'],
                ],
                'required' => ['name', 'user_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
