<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `wordpress_migration_create`: the Engine's
 * `POST /wordpress/migrations`, on the panel's own server.
 */
final class WordpressMigrationCreateTool extends AccountEngineTool
{
    public const string NAME = 'wordpress_migration_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/wordpress/migrations';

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
            'title' => 'Start a WordPress site migration',
            'description' => 'Accepts the source site URL and how to reach it, stores the wp-admin password encrypted on the migration record, and queues the migration job. The Engine logs into the source wp-admin with admin_username and password, installs PanelAlpha Migrator there itself and removes the copy it installed when the migration ends; nobody installs a plugin by hand. login_url names a custom login page. source_ip reaches the source at that public address with its own Host, e.g. while its DNS already points elsewhere. Check the same body first with POST /wordpress/migrations/test and pass the `domain` it answers: without `domain` a start takes it from `url`, and once the job has found the site\'s real home it moves to that home\'s domain (without www.) when it differs and is free, and fails when it is taken. Returns 202 with the record id and status pending. The response never includes the password. The migration runs asynchronously in a chain of bounded queue jobs and can take from minutes to several hours on a large site. Poll the get endpoint every 1-2 minutes until status is completed, failed or cancelled; do not start a second migration for the same site while this one is running. The site keeps its own domain: a new empty classic project is created on it with no tunnel (or the existing `project` is used), the source sends the transfer to this engine\'s IPv4 whatever the domain\'s DNS says, and with PanelAlpha Connect a preview tunnel shows the site until the DNS points here. Then the engine issues the certificate and removes the preview by itself. Every call to the source plugin\'s transfer routes carries the import\'s own token. A transfer already running on the source that this engine did not start is never taken over: remote_sync fails naming it, and a resume after it has finished goes on. An engine whose default IPv4 is not public, and not mapped to a public address in the IPv4 NAT map, answers 409 engine_address_private and stores nothing, since the source could not send the transfer to it; EGRESS_ALLOW_PRIVATE lifts that for a source on the same private network.',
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
                    'description' => 'Domain the imported site gets. Defaults to the source host, lowercased, without a leading www. The site keeps its URLs when this equals the source host; otherwise the plugin rewrites them to this domain. 422 domain_taken when a project on this engine already has it; 422 domain_required for an IP source on an engine without PanelAlpha Connect. Example: example.com.',
                    'type' => 'string',
                ],
                'project' => [
                    'description' => 'Import into this existing classic project, on its own domain, instead of creating one. Its docroot (and the source subdirectory) must hold nothing but the placeholder index.html: 422 project_not_found, project_not_eligible, project_not_empty, or domain_mismatch when `domain` names another domain. Example: shop.',
                    'type' => 'string',
                ],
                'project_name' => [
                    'description' => 'Name of the project the import creates. Without it the name is derived from the domain and suffixed when taken; a taken project_name is 422 name_taken. Example: examplecom.',
                    'type' => 'string',
                ],
            ], [
                'url',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
