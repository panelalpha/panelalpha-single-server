<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_bandwidth`: the Engine's
 * `GET /projects/{username}/domains/{domain}/bandwidth`.
 */
final class DomainBandwidthTool extends EngineTool
{
    public const string NAME = 'domain_bandwidth';

    public const string TOOLSET = 'bandwidth';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/bandwidth';

    public const array QUERY = [
        'start' => 'start',
        'end' => 'end',
        'group_by' => 'group_by',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get bandwidth time series for a domain',
            'description' => 'Values are bytes. Transfer is every response, robots included, so it exceeds the viewed traffic AWStats reports. Missing AWStats data is an empty object, not an error.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'start' => [
                    'description' => 'Example: 2026-09-01.',
                    'type' => 'string',
                ],
                'end' => [
                    'description' => 'Example: 2026-09-30.',
                    'type' => 'string',
                ],
                'group_by' => [
                    'description' => 'One of: day, month.',
                    'type' => 'string',
                ],
            ], [
                'domain',
                'start',
                'end',
                'group_by',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
