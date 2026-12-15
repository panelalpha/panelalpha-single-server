<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `cdn_security_level_set`: set a domain's Cloudflare security level, the Engine's
 * `PUT /projects/{username}/domains/{domain}/cdn/security-level`.
 */
final class CdnSecurityLevelSetTool extends EngineTool
{
    public const string NAME = 'cdn_security_level_set';

    public const string TOOLSET = 'cloudflare';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/cdn/security-level';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public const array BODY = [
        'level' => 'level',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a domain\'s Cloudflare security level',
            'description' => 'Sets the Cloudflare zone `security_level`, including `under_attack` for the "I am under attack" mode. The level applies to the whole zone, so it is refused with 409 `cloudflare_zone_shared` while another project on this engine has a hostname in the same zone; the project\'s own live or staging copy does not count. Needs the project\'s Cloudflare API token, which only a container-based project can hold. Refuses with 422 when the project has no Cloudflare API token or the token lacks Zone Settings Edit, and with 404 when Cloudflare has no zone for the domain. A token Cloudflare does not accept at all (invalid, expired or revoked) is refused with 422 `cloudflare_token_invalid`. A token that may not list the zone is refused with 422 naming Zone Read. When Cloudflare refuses the request for another reason, 422 `cloudflare_request_refused` carries its message; while it rate-limits the token, 503 `cloudflare_rate_limited`; when it fails or cannot be reached, 502 `cloudflare_unavailable`. Retry the last two later.',
            'inputSchema' => self::input([
                'domain' => [
                    'description' => 'One of the project\'s domains or aliases. The zone and DNS record are those of this exact name.',
                    'type' => 'string',
                ],
                'level' => [
                    'description' => 'One of: off, essentially_off, low, medium, high, under_attack. Example: under_attack.',
                    'type' => 'string',
                ],
            ], [
                'domain',
                'level',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
