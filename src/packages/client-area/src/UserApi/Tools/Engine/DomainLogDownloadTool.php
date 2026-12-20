<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_log_download`: download a domain log file, the Engine's
 * `GET /projects/{username}/domains/{domain}/log-files/{filename}`.
 */
final class DomainLogDownloadTool extends EngineTool
{
    public const string NAME = 'domain_log_download';

    public const string TOOLSET = 'domainlogfiles';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/log-files/{filename}';

    public const bool RETURNS_FILE = true;

    public const array PATH = [
        'domain' => 'domain',
        'filename' => 'filename',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Download a domain log file',
            'description' => 'Download a domain log file',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'filename' => [
                    'type' => 'string',
                ],
                'offset' => [
                    'description' => 'Byte to start reading at. Default 0; pass the previous result\'s next_offset to continue.',
                    'minimum' => 0,
                    'type' => 'integer',
                ],
                'length' => [
                    'description' => 'Bytes to read, at most 49152 (the default). The result says whether there is `more`.',
                    'minimum' => 1,
                    'maximum' => 49152,
                    'type' => 'integer',
                ],
            ], [
                'domain',
                'filename',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
