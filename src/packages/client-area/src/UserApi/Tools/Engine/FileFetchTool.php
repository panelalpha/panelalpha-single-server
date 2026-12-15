<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `file_fetch`: fetch an http or https URL into the project, the Engine's
 * `POST /projects/{username}/files/fetch`.
 */
final class FileFetchTool extends EngineTool
{
    public const string NAME = 'file_fetch';

    public const string TOOLSET = 'files';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/fetch';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'url' => 'url',
        'path' => 'path',
        'filename' => 'filename',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Fetch an http or https URL into the project',
            'description' => 'Download an http(s) URL into the project as the account. The engine fetches it from core, so it refuses a URL whose host resolves to an internal address (loopback, link-local, a private or reserved range, the Docker and tenant networks) or that redirects to one. The refusal is 422 with `problems[{field: url, code: host_refused}]`; RFC1918/ULA are allowed only with `EGRESS_ALLOW_PRIVATE=true`. A download that fails is 422 with `problems[{field: url, code: download_failed, reason}]`, reason one of resolve, connect, timeout, http (with http_status), tls, interrupted or other; a file the account cannot write is `problems[{field: path, code: write_failed}]`.',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'Example: https://example.com/plugin.zip.',
                    'type' => 'string',
                ],
                'path' => [
                    'description' => 'Example: /example.com/public_html.',
                    'type' => 'string',
                ],
                'filename' => [
                    'description' => 'Example: plugin.zip.',
                    'type' => 'string',
                ],
            ], [
                'url',
                'path',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
