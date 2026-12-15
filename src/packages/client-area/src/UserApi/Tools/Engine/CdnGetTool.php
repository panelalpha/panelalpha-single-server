<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `cdn_get`: read a domain's Cloudflare CDN status, the Engine's
 * `GET /projects/{username}/domains/{domain}/cdn`.
 */
final class CdnGetTool extends EngineTool
{
    public const string NAME = 'cdn_get';

    public const string TOOLSET = 'cloudflare';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/cdn';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a domain\'s Cloudflare CDN status',
            'description' => 'Maps the domain to the Cloudflare zone the project token can see, then reports the zone\'s `security_level` and `development_mode` and whether the domain\'s DNS record is proxied. Needs the project\'s Cloudflare API token, which only a container-based project can hold. Refuses with 422 when the project has no Cloudflare API token, or the token lacks Zone Settings Read or Zone DNS Read (the problem names which), and with 404 when Cloudflare has no zone for the domain. A token Cloudflare does not accept at all (invalid, expired or revoked) is refused with 422 `cloudflare_token_invalid`. A token that may not list the zone is refused with 422 naming Zone Read. When Cloudflare refuses the request for another reason, 422 `cloudflare_request_refused` carries its message; while it rate-limits the token, 503 `cloudflare_rate_limited`; when it fails or cannot be reached, 502 `cloudflare_unavailable`. Retry the last two later.',
            'inputSchema' => self::input([
                'domain' => [
                    'description' => 'One of the project\'s domains or aliases. The zone and DNS record are those of this exact name.',
                    'type' => 'string',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
