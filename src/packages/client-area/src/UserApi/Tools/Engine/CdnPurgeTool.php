<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `cdn_purge`: purge a domain's Cloudflare cache, the Engine's
 * `POST /projects/{username}/domains/{domain}/cdn/purge`.
 */
final class CdnPurgeTool extends EngineTool
{
    public const string NAME = 'cdn_purge';

    public const string TOOLSET = 'cloudflare';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    /** It throws away for good what it replaces or removes: `confirm` is required ({@see McpTool::requiresConfirmation()}). */
    public const bool CONFIRMS = true;

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/cdn/purge';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public const array BODY = [
        'everything' => 'everything',
        'files' => 'files',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Purge a domain\'s Cloudflare cache',
            'description' => 'Sends `everything=true` to purge the whole zone cache, or `files` with up to 30 URLs to purge those. Each URL must be on one of the project\'s own hostnames (its domains, their aliases and its tunnel hostnames), or the request is refused with 422. Purging everything is refused with 409 `cloudflare_zone_shared` while another project on this engine has a hostname in the same zone; the project\'s own live or staging copy does not count. Needs the project\'s Cloudflare API token, which only a container-based project can hold. Refuses with 422 when the project has no Cloudflare API token or the token lacks Zone Cache Purge, and with 404 when Cloudflare has no zone for the domain. A token Cloudflare does not accept at all (invalid, expired or revoked) is refused with 422 `cloudflare_token_invalid`. A token that may not list the zone is refused with 422 naming Zone Read. When Cloudflare refuses the request for another reason, 422 `cloudflare_request_refused` carries its message; while it rate-limits the token, 503 `cloudflare_rate_limited`; when it fails or cannot be reached, 502 `cloudflare_unavailable`. Retry the last two later.',
            'inputSchema' => self::input([
                'domain' => [
                    'description' => 'One of the project\'s domains or aliases. The zone and DNS record are those of this exact name.',
                    'type' => 'string',
                ],
                'everything' => [
                    'description' => 'Purge the whole cache.',
                    'type' => 'boolean',
                ],
                'files' => [
                    'description' => 'Up to 30 URLs on the project\'s own hostnames to purge instead of the whole cache.',
                    'type' => 'array',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
