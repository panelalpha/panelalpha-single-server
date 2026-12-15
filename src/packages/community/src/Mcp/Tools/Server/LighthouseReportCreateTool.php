<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `lighthouse_report_create`: the Engine's
 * `POST /lighthouse/generate-report`, on the panel's own server.
 */
final class LighthouseReportCreateTool extends AccountEngineTool
{
    public const string NAME = 'lighthouse_report_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/lighthouse/generate-report';

    public const array BODY = [
        'url' => 'url',
        'desktop_preset' => 'desktop_preset',
        'no_local_resolve' => 'no_local_resolve',
        'strip_screenshot' => 'strip_screenshot',
        'summary' => 'summary',
    ];

    public const array DEFAULTS = [
        'strip_screenshot' => '1',
        'summary' => '1',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Generate a Lighthouse performance report',
            'description' => 'Measures a page of a project on this engine: the URL\'s host must be a domain hosted here, and a page that redirects to any other host has its report withheld. Both answer 422.',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'A page on a domain hosted on this engine. Example: https://shop.panelalpha.online/.',
                    'type' => 'string',
                ],
                'desktop_preset' => [
                    'type' => 'boolean',
                ],
                'no_local_resolve' => [
                    'description' => 'Look the domain up in public DNS instead of sending it straight to this engine. The domain must still be hosted here.',
                    'type' => 'boolean',
                ],
                'strip_screenshot' => [
                    'description' => 'Drop every embedded data: URI -- the final screenshot, the filmstrip thumbnails, the full-page screenshot -- leaving null and a <key>StrippedBytes count. They dwarf the score/metric data and cannot be rendered inline anyway. This tool sends 1 when it is omitted.',
                    'type' => 'boolean',
                ],
                'summary' => [
                    'description' => 'Return only the scores: the URLs, the category scores and, per audit, its title, score and displayed value. No audit details. This tool sends 1 when it is omitted.',
                    'type' => 'boolean',
                ],
            ], [
                'url',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
