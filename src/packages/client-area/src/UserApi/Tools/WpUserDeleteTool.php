<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_delete`: a user deleted from a WordPress site.
 */
final class WpUserDeleteTool extends RouteTool
{
    public const string NAME = 'wp_user_delete';

    public const string ROUTE = 'client-area.projects.wordpress.users.destroy';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array PARAMETERS = ['userId' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a WordPress user',
            'description' => 'Delete a user from a WordPress site.',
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
