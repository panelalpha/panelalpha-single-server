<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_role_list`: the roles a container project's application gives its
 * users.
 */
final class AppRoleListTool extends RouteTool
{
    public const string NAME = 'app_role_list';

    public const string ROUTE = 'client-area.projects.users.roles';

    public const string TOOLSET = 'app-users';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List an application\'s roles',
            'description' => 'List the roles a container project\'s application gives its users (pass one to app_user_create).',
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
