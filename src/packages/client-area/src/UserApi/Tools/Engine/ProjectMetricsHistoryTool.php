<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_metrics_history`: get a project's CPU and memory over 1 hour, 24 hours, 7 days or 30 days, the Engine's
 * `GET /projects/{username}/metrics/history`.
 */
final class ProjectMetricsHistoryTool extends EngineTool
{
    public const string NAME = 'project_metrics_history';

    public const string TOOLSET = 'usage';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/metrics/history';

    public const array QUERY = [
        'range' => 'range',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a project\'s CPU and memory over 1 hour, 24 hours, 7 days or 30 days',
            'description' => 'The project\'s DinD container as a whole: its applications and its own Docker daemon. Sampled every minute; the buckets are those of GET /metrics/history (1h = 1 minute, 24h = 10 minutes, 7d = 1 hour, 30d = 6 hours). 7d and 30d read hourly averages, which appear a few minutes after each hour. cpu_percent counts one core as 100. memory_bytes leaves out page cache the kernel can drop at once, as `docker stats` does. A bucket with no samples carries only its period.',
            'inputSchema' => self::input([
                'range' => [
                    'description' => 'One of: 1h, 24h, 7d, 30d.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
