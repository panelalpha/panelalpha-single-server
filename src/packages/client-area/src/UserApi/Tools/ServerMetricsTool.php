<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `server_metrics`: the server's CPU, memory and disk over a period, for the
 * Community panel's owner. It runs the route, so it is refused wherever the
 * route is (a paid edition's client, a multi-server panel).
 */
final class ServerMetricsTool extends RouteTool
{
    public const string NAME = 'server_metrics';

    public const string ROUTE = 'client-area.hosting.metrics';

    public const string TOOLSET = 'usage';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the server\'s metrics',
            'description' => 'Read the server\'s CPU, memory and disk over a period. Only the Community panel answers it, for its owner; a paid edition keeps the server\'s figures from its clients, and a multi-server panel has no one server.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    // The route's own periods (`routes/hosting.php`, `whereIn('period', …)`).
                    'period' => ['type' => 'string', 'enum' => ['current', 'last-5-minutes', 'last-hour', 'last-12-hours'], 'description' => 'The period: `current` (the latest reading), `last-5-minutes`, `last-hour` or `last-12-hours`.'],
                ],
                'required' => ['period'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
