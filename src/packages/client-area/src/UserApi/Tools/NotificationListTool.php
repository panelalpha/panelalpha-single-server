<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `notification_list`: the user's notifications, newest first.
 */
final class NotificationListTool extends RouteTool
{
    public const string NAME = 'notification_list';

    public const string ROUTE = 'notification.list';

    public const string TOOLSET = 'account';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List your notifications',
            'description' => 'List your notifications, newest first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Notifications per page, at most 100.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
