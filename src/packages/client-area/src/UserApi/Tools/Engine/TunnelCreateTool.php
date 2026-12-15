<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `tunnel_create`: attach a public tunnel hostname to a domain, the Engine's
 * `POST /projects/{username}/domains/{domain}/tunnels`.
 */
final class TunnelCreateTool extends EngineTool
{
    public const string NAME = 'tunnel_create';

    public const string TOOLSET = 'tunnels';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/tunnels';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public const array BODY = [
        'hostname' => 'hostname',
        'provider' => 'provider',
        'purpose' => 'purpose',
        'ttl_minutes' => 'ttl_minutes',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Attach a public tunnel hostname to a domain',
            'description' => 'Registers a public hostname that reaches this domain without any DNS record of your own. The `panelalpha` provider allocates a name under panelalpha.online through the licensing proxy -- the way to give an application a public address with a trusted certificate on an engine with no DNS of its own. The proxy forwards each name with itself as `Host`, and the domain\'s site answers to it. Attach the project\'s own name to the project domain of the same name. A project may also add a few sibling names beside it, such as `api-<name>.panelalpha.online`, for an application that routes by Host to fixed extra names; the application has to accept those names, so its prefixes must be configurable. Nested names such as `api.<name>.panelalpha.online` are not available: an application that needs them needs a domain of the customer\'s own plus addon domains. Labels are first come, first served across the fleet, so a name in use is refused; deleting the tunnel releases it again. `cloudflare` puts a CNAME in a zone the project\'s own API token controls, so it fits a custom domain; set the token first with PUT /projects/{username}/settings/cloudflare-api-token. The hostname\'s zone is looked up before the project\'s tunnel is created or started. A token Cloudflare does not accept answers 422 `cloudflare_token_invalid`; one missing a permission answers 422 `cloudflare_permission_denied` naming it (Account · Cloudflare Tunnel · Edit, Zone · Zone · Read or Zone · DNS · Edit); any other refusal 422 `cloudflare_request_refused` with Cloudflare\'s message; a rate limit 503 `cloudflare_rate_limited` and an outage 502 `cloudflare_unavailable`, both worth retrying later. Omit `hostname` with the `panelalpha` provider and the engine allocates a free `preview-<8 random [a-z0-9]>` label under panelalpha.online; it draws a new label when one is taken, and answers 409 `tunnel_hostname_unavailable` when five labels in a row are. `purpose` separates a long-lived address (`default`) from one a preview opens (`preview`); `ttl_minutes` gives either a lifetime the engine enforces -- returned as `valid_until`, and stored under `details.expires_at` -- 24 hours for a `preview` tunnel that does not name one. The proxy\'s own `details.valid_until` is a separate value the engine does not act on. An expired tunnel is removed by the engine and never returned by GET.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'hostname' => [
                    'description' => 'The public hostname to attach. For the panelalpha provider it must be a single label under panelalpha.online: the name of the domain it is attached to, or a sibling of it such as `api-<name>.panelalpha.online`. Omit it with panelalpha and the engine allocates a `preview-<8>` label. Required for cloudflare. Example: my-shop.panelalpha.online.',
                    'type' => 'string',
                ],
                'provider' => [
                    'description' => 'Defaults to panelalpha. One of: cloudflare, panelalpha. Example: panelalpha.',
                    'type' => 'string',
                ],
                'purpose' => [
                    'description' => 'What the address is for. Defaults to default. A panelalpha preview reaches the site as its domain, so WordPress answers instead of redirecting; the proxy swaps the preview name back into links, redirects and cookies. One of: default, preview. Example: preview.',
                    'type' => 'string',
                ],
                'ttl_minutes' => [
                    'description' => 'Minutes until the engine removes the tunnel. Omit it and a preview tunnel lasts 1440 minutes (24 h); a default tunnel then never expires.',
                    'minimum' => 5,
                    'maximum' => 43200,
                    'type' => 'integer',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
