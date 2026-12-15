<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_user_list`: the users of a container project's application.
 */
final class AppUserListTool extends RouteTool
{
    public const string NAME = 'app_user_list';

    public const string ROUTE = 'client-area.projects.users.index';

    public const string TOOLSET = 'app-users';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List an application\'s users',
            'description' => 'List the users of a container project\'s application (its admin accounts).',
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
