<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `notification_delete`: one of the user's notifications, deleted.
 */
final class NotificationDeleteTool extends RouteTool
{
    public const string NAME = 'notification_delete';

    public const string ROUTE = 'notification.delete';

    public const string TOOLSET = 'account';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['id' => 'notification_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a notification',
            'description' => 'Delete one of your notifications.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'notification_id' => ['type' => 'string', 'description' => 'The notification\'s id, as notification_list answers it.'],
                ],
                'required' => ['notification_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
