<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_visitors_breakdown`: the Engine's
 * `GET /projects/{username}/domains/{domain}/visitors/{dimension}`.
 */
final class DomainVisitorsBreakdownTool extends EngineTool
{
    public const string NAME = 'domain_visitors_breakdown';

    public const string TOOLSET = 'usage';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/visitors/{dimension}';

    public const array QUERY = [
        'start' => 'start',
        'end' => 'end',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a visitor breakdown for a domain',
            'description' => 'Breakdown visits are the hits/visits from the AWStats section for every calendar month overlapping start/end; they are not clipped to the day range. Geo dimensions (countries, continents, regions) are empty until `geolocation:database update` has stored a local City MMDB. status_codes gives hits and bytes per HTTP status, clipped to the day range; AWStats does not tell 200 from 304, so those share one `200/304` row. Device and device-brand are not implemented.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'dimension' => [
                    'description' => 'One of: pages, countries, continents, regions, referrers, os, browsers, status_codes.',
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
            ], [
                'domain',
                'dimension',
                'start',
                'end',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
