<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_user_delete`: a user of a container project's application, deleted.
 */
final class AppUserDeleteTool extends RouteTool
{
    public const string NAME = 'app_user_delete';

    public const string ROUTE = 'client-area.projects.users.destroy';

    public const string TOOLSET = 'app-users';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an application user',
            'description' => 'Delete a user of a container project\'s application.',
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
