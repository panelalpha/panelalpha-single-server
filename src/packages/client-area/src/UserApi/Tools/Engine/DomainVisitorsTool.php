<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_visitors`: the Engine's
 * `GET /projects/{username}/domains/{domain}/visitors`.
 */
final class DomainVisitorsTool extends EngineTool
{
    public const string NAME = 'domain_visitors';

    public const string TOOLSET = 'usage';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/visitors';

    public const array QUERY = [
        'start' => 'start',
        'end' => 'end',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get visitor overview for a domain',
            'description' => 'Unique visitors, total hits, visits by day, and session length. start/end clip DAY-backed fields (total hits, visits.records, visits.total) and bound session_length, the estimated average session length per day in seconds. unique, visits_length (a SESSION histogram), and all visitor breakdowns are the overlapping calendar months, not unique-in-range. Missing AWStats data is zeros, not an error. Period aliases such as last-week stay in the client.',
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
            ], [
                'domain',
                'start',
                'end',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
