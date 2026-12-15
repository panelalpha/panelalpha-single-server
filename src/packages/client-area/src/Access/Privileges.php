<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Privilege names understood by the Client Area. The project payload carries
 * the list the current user has; the CA shows/hides features with
 * privileges.includes(...) and the `privilege:` middleware enforces them.
 *
 * Names come from the old panel (EnsureUserHasPrivilege::$rolePrivileges).
 *
 * Single-user editions (Community) grant ALL minus MULTI_USER; the paid
 * product's owner gets PAID. Every privilege of the old list is granted as the
 * old panel granted it, except the two it took from every Engine project
 * (ENGINE_UNSUPPORTED, NOT_APPLICABLE).
 */
final class Privileges
{
    /** @var list<string> */
    public const GENERAL = [
        'general.manage_labels',
        'general.refresh_thumbnail',
        'general.change_domain',
        'general.create_staging',
        'general.push_to_live',
        'general.push_to_staging',
        'general.view_logs',
        'general.view_php_logs',
        'general.view_webserver_logs',
        'general.view_reports',
        'general.delete_instance',
        'general.manage_shared_access',
        'general.copy_instance',
        'general.preview_instance',
        'general.collaboration',
        'general.manage_git',
        'general.redeploy',
        'general.manage_users',
    ];

    /**
     * Only for a user who owns the server (Community's one user): changing a
     * project's limits. With an Admin Area the administrator sets the limits on
     * the plan and the hosting account, as in the old panel, so the paid
     * product never grants it and its clients see the limits read-only.
     *
     * @var list<string>
     */
    public const SERVER_OWNER = [
        'general.manage_limits',
    ];

    /** Rights to create/install and to control a running deploy (old panel guards these with `service.create_instance`). */
    public const SERVICE = [
        'service.create_instance',
    ];

    /** @var list<string> */
    public const WORDPRESS = [
        'wordpress.create_sso_link',
        'wordpress.update',
        'wordpress.manage_auto_update',
        'wordpress.manage_backups',
        'wordpress.manage_auto_backup',
        'wordpress.update_site_name',
        'wordpress.clear_cache',
        'wordpress.manage_maintenance_mode',
        'wordpress.manage_debug_mode',
        'wordpress.manage_themes',
        'wordpress.manage_plugins',
        'wordpress.manage_config',
        'wordpress.manage_users',
        // The Edge Cache page: the old panel offered it only on a WP Cloud
        // server, and an Engine project never is one, so the page stays hidden.
        'wordpress.manage_edge_cache',
        'wordpress.manage_search_engine_indexing',
        // The Security page: a plan's `other.disabled_privileges` takes it away
        // to hide the page, and the forced HTTPS redirect and search engine
        // indexing need it besides their own privilege. Not in WORDPRESS_ONLY:
        // the page also carries the certificate and forced HTTPS cards every
        // project type has.
        'wordpress.manage_security',
        'wordpress.view_logs',
        'wordpress.view_installation_details',
        'wordpress.manage_mcp',
    ];

    /**
     * The WordPress privileges whose endpoints answer only for a detected
     * WordPress project (`WordPressController` refuses others with 422), so the
     * CA does not call them for another project type; it loads maintenance and
     * debug mode on every project page when the privileges are there. The
     * WordPress error log is withheld too, as the old panel did. Not
     * `wordpress.update_site_name`: every project has a panel name.
     *
     * @var list<string>
     */
    public const WORDPRESS_ONLY = [
        'wordpress.create_sso_link',
        'wordpress.update',
        'wordpress.manage_auto_update',
        'wordpress.clear_cache',
        'wordpress.manage_maintenance_mode',
        'wordpress.manage_debug_mode',
        'wordpress.manage_themes',
        'wordpress.manage_plugins',
        'wordpress.manage_config',
        'wordpress.manage_users',
        'wordpress.manage_search_engine_indexing',
        'wordpress.view_logs',
        'wordpress.view_installation_details',
        'wordpress.manage_mcp',
    ];

    /**
     * Withheld from a container project: the Engine's PHP error log is the
     * host PHP-FPM's, which a project in its own containers never writes.
     *
     * @var list<string>
     */
    public const CLASSIC_ONLY = [
        'general.view_php_logs',
    ];

    /** @var list<string> */
    public const HOSTING = [
        'hosting.manage_domains',
        'hosting.manage_ssl',
        'hosting.manage_ftp',
        'hosting.manage_sftp',
        'hosting.manage_mysql',
        'hosting.manage_cron',
        'hosting.manage_file_manager',
        'hosting.phpmyadmin_sso',
        'hosting.change_php_version',
        'hosting.manage_php_settings',
        'hosting.manage_proxy_routing',
        'hosting.manage_containers',
        'hosting.manage_env_file',
    ];

    /**
     * Only meaningful when an application can have more than one user
     * (Pro, Multi). Single-user editions must not grant them – the CA then
     * hides shared access entirely.
     *
     * @var list<string>
     */
    public const MULTI_USER = [
        'general.manage_shared_access',
    ];

    /**
     * Known to the CA, but the Engine has no API behind them: there is no
     * end-user control panel to sign in to (the old panel took it from every
     * such project too).
     *
     * @var list<string>
     */
    public const ENGINE_UNSUPPORTED = [
        'hosting.control_panel_sso',
    ];

    /**
     * The service's DNS and e-mail pages and the project's Cloudflare page:
     * they need the service's DNS or e-mail server, which only the paid
     * product's Admin Area has, so Community never grants them.
     *
     * @var list<string>
     */
    public const SERVICE_SERVERS = [
        'hosting.manage_email',
        'hosting.manage_dns',
        'wordpress.manage_cloudflare',
    ];

    /**
     * Granted by no edition: `wordpress.manage_multisite` needs a WordPress
     * on a WP Cloud server (as in the old panel), and an Engine project never
     * is one.
     *
     * @var list<string>
     */
    public const NOT_APPLICABLE = [
        'wordpress.manage_multisite',
    ];

    /**
     * The project's CDN page (`general.manage_cdn`): only the paid product has
     * a CDN provider (Fastly in the Admin Area), so only it grants the
     * privilege, to every owner and the developer and full-access roles. The
     * Client Area offers the page only for a project with `cdn_enabled`.
     *
     * @var list<string>
     */
    public const CDN_PROVIDER = [
        'general.manage_cdn',
    ];

    /**
     * The project's report provider tag opt-out (`PUT /projects/{id}/reporting/tag`):
     * only the paid product has a report provider (Google Analytics in the
     * Admin Area), so only it grants the privilege.
     *
     * @var list<string>
     */
    public const REPORT_PROVIDER = [
        'general.manage_reporting',
    ];

    /**
     * Everything an owner can have. Single-user editions subtract MULTI_USER.
     *
     * @var list<string>
     */
    public const ALL = [...self::GENERAL, ...self::SERVER_OWNER, ...self::SERVICE, ...self::WORDPRESS, ...self::HOSTING];

    /**
     * Everything an owner can have in the paid product: `ALL` without
     * SERVER_OWNER, plus the DNS, e-mail and Cloudflare privileges, the CDN's
     * and the report provider's.
     *
     * @var list<string>
     */
    public const PAID = [
        ...self::GENERAL, ...self::SERVICE, ...self::WORDPRESS, ...self::HOSTING,
        ...self::SERVICE_SERVERS, ...self::CDN_PROVIDER, ...self::REPORT_PROVIDER,
    ];

    /**
     * The privileges the project payload carries: a project that is not a
     * detected WordPress loses WORDPRESS_ONLY (the same test as the
     * `WordPressController` guard, so a project still being detected is
     * treated as not WordPress), and a container project loses CLASSIC_ONLY.
     *
     * @param  list<string>  $privileges
     * @return list<string>
     */
    public static function forProject(array $privileges, Application $application): array
    {
        if ($application->type !== Application::TYPE_WORDPRESS) {
            $privileges = array_diff($privileges, self::WORDPRESS_ONLY);
        }
        if ($application->isContainer()) {
            $privileges = array_diff($privileges, self::CLASSIC_ONLY);
        }

        return array_values($privileges);
    }

    /**
     * What turning a domain's forced HTTPS redirect on or off needs, wherever
     * it is changed: the SSL settings route the Security page calls, and a
     * domain update that carries `force_https_redirect`. Besides the
     * certificate privilege it needs the Security page's own, which a plan
     * can switch off.
     *
     * @var list<string>
     */
    public const FORCED_HTTPS = ['hosting.manage_ssl', 'wordpress.manage_security'];

    /**
     * What turning search engine indexing on or off needs, wherever it is
     * changed: the indexing route the Security page calls, and a write of
     * the WordPress `blog_public` option it stands for.
     *
     * @var list<string>
     */
    public const SEARCH_ENGINE_INDEXING = ['wordpress.manage_search_engine_indexing', 'wordpress.manage_security'];
}
