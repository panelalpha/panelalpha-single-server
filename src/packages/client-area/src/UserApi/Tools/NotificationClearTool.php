<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `notification_clear`: the user's notifications, deleted.
 */
final class NotificationClearTool extends RouteTool
{
    public const string NAME = 'notification_clear';

    public const string ROUTE = 'notification.clear';

    public const string TOOLSET = 'account';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete your notifications',
            'description' => 'Delete your notifications, all of them or those up to a time.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'delete_at' => ['type' => 'string', 'description' => 'Delete those up to this time (ISO 8601); now when left out.'],
                ],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
