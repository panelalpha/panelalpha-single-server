<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `container_metrics`: get CPU and memory of each container inside a project, the Engine's
 * `GET /projects/{username}/containers/metrics`.
 */
final class ContainerMetricsTool extends EngineTool
{
    public const string NAME = 'container_metrics';

    public const string TOOLSET = 'usage';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/containers/metrics';

    public const array QUERY = [
        'range' => 'range',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get CPU and memory of each container inside a project',
            'description' => 'Without range: each container\'s latest sample (taken every minute). With range: each container\'s history in the buckets of GET /metrics/history. cpu_percent counts one core as 100; memory_bytes leaves out page cache the kernel can drop at once, as `docker stats` does. memory_limit_bytes is the most the container can use: its own limit or its project\'s, whichever is lower.',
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
