<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `notification_mark_read`: the user's notifications marked read.
 */
final class NotificationMarkReadTool extends RouteTool
{
    public const string NAME = 'notification_mark_read';

    public const string ROUTE = 'notification.mark_as_read';

    public const string TOOLSET = 'account';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Mark notifications read',
            'description' => 'Mark your notifications read, all of them or those up to a time.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'read_at' => ['type' => 'string', 'description' => 'Mark those up to this time read (ISO 8601); now when left out.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
