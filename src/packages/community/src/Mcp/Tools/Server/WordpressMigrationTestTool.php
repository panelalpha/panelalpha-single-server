<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_test`: the Engine's
 * `POST /wordpress/migrations/test`, on the panel's own server.
 */
final class WordpressMigrationTestTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_test';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/wordpress/migrations/test';

    public const array BODY = [
        'url' => 'url',
        'login_url' => 'login_url',
        'username' => 'admin_username',
        'password' => 'password',
        'source_ip' => 'source_ip',
        'domain' => 'domain',
        'project' => 'project',
        'project_name' => 'project_name',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Test the connection to a WordPress site before migrating it',
            'description' => 'Takes the same body as starting a migration and runs its first step synchronously: it finds the source\'s wp-admin login page and logs in with admin_username and password (the only method the panel sends: the Engine installs PanelAlpha Migrator on the source itself when the migration runs). Creates no record and changes nothing on the source. Answers 200 either way: ok true with the site URL, the login URL, the REST mode and the WordPress version, or ok false with error_type and message. error_type is unreachable, tls (the certificate did not verify), not_wordpress, cloudflare (a Cloudflare challenge blocks the login), login_failed (wrong wp-admin credentials), plugin_outdated (the source still runs the old wordpress-migrator plugin: delete it from the source and test again), engine_address_private (this engine\'s default IPv4 is not public and not mapped to a public address, so the source could not send the transfer to it), or one of the start\'s target refusals: domain_taken (ask for another domain), domain_required (an IP source on an engine without PanelAlpha Connect), domain_mismatch, project_not_found, project_not_eligible, project_not_empty or name_taken. domain is the domain the import would get, from the site\'s own home (lowercased, without www.) unless `domain` or `project` says otherwise; null when an IP source gets a panelalpha.online name. Send it as `domain` when starting. The test gives up after 30 seconds of waiting on the source (error_type unreachable), and at most two tests run at once: one more answers 429, try it again in a moment.',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'Source WordPress site URL. It, and every address it redirects to, must be public and not the Engine\'s own: loopback, link-local, private, reserved and Docker network addresses are refused, private ones unless the operator sets EGRESS_ALLOW_PRIVATE. Example: https://example.com/blog.',
                    'type' => 'string',
                ],
                'login_url' => [
                    'description' => 'The login page, when it is not <url>/wp-login.php (e.g. a custom login path). Example: https://example.com/secret-login.',
                    'type' => 'string',
                ],
                'admin_username' => [
                    'description' => 'Required: wp-admin username on the source site (not a hosting account name). Example: admin.',
                    'type' => 'string',
                ],
                'password' => [
                    'description' => 'Required: wp-admin password. Never returned in any response; a started migration keeps it encrypted. Example: secret.',
                    'type' => 'string',
                ],
                'source_ip' => [
                    'description' => 'Reach the source at this public address with its own Host. Loopback, link-local, private, reserved and the Engine\'s own addresses are refused, private ones unless the operator sets EGRESS_ALLOW_PRIVATE.',
                    'type' => 'string',
                ],
                'domain' => [
                    'description' => 'Domain the import would get; as on start. Example: example.com.',
                    'type' => 'string',
                ],
                'project' => [
                    'description' => 'Existing classic project to import into; as on start.',
                    'type' => 'string',
                ],
                'project_name' => [
                    'description' => 'Name of the project the import would create; as on start.',
                    'type' => 'string',
                ],
            ], [
                'url',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
