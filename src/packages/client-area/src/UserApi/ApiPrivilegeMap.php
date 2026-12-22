<?php

namespace PanelAlpha\ClientArea\UserApi;

/**
 * Which Client Area privilege a user API call on a project needs, so a token
 * reaches a project exactly as far as its user does in the Client Area.
 *
 * An Engine operation belongs to an area: the path segment after
 * `/projects/{username}/` for a REST operation (`domains`, `mysql`, …; the
 * project itself is ``), the toolset for an MCP tool. The privileges are the
 * ones the {@see \PanelAlpha\ClientArea\Contracts\AccessResolver} gives the
 * user on that project (an owner's: what the plan does not disable; a share's:
 * its role's, within the plan).
 *
 * - A read needs only the project in reach (view access), unless it hands
 *   out a credential, content or a hosting list (cron jobs) the Client Area
 *   shows only behind its page's privilege: an MCP tool with `secret` access, a REST
 *   read in one of {@see self::SECRET_AREAS}, or an Engine tool's read there
 *   or in {@see self::SECRET_ENGINE_TOOLS} ({@see self::engineTool()}). Those
 *   need the area's privilege, as a write does.
 * - A write (any other verb, deletes included) needs the area's privilege.
 * - An area the map does not name is the owner's alone: a write there is
 *   refused to every share.
 *
 * Deleting, transferring or taking over the project itself is never a
 * share's: the panel answers the project delete itself and only for its
 * owner.
 */
final class ApiPrivilegeMap
{
    /** @var array<string, string> */
    public const array AREAS = [
        'domains' => 'hosting.manage_domains',
        'mysql' => 'hosting.manage_mysql',
        'files' => 'hosting.manage_file_manager',
        'uploads' => 'hosting.manage_file_manager',
        'ftp-accounts' => 'hosting.manage_ftp',
        'sftp-accounts' => 'hosting.manage_sftp',
        'ssh' => 'hosting.manage_sftp',
        'cron-jobs' => 'hosting.manage_cron',
        // The custom INI settings, the area's only write: the privilege of the Client Area's own PHP settings page.
        'php' => 'hosting.manage_php_settings',
        'containers' => 'hosting.manage_containers',
        'app' => 'hosting.manage_containers',
        'env-vars' => 'hosting.manage_env_file',
        'app-credentials' => 'hosting.manage_env_file',
        'app-users' => 'general.manage_users',
        'git' => 'general.manage_git',
        'source' => 'general.manage_git',
        'source-inspection' => 'general.manage_git',
        'deploys' => 'general.redeploy',
        'deploy-cancel' => 'general.redeploy',
        'deploy-archive' => 'general.redeploy',
        'rebuild' => 'general.redeploy',
        'inspect' => 'general.redeploy',
        'tasks' => 'general.redeploy',
        'deploy-log' => 'general.view_logs',
        'backups' => 'wordpress.manage_backups',
        'backup-schedule' => 'wordpress.manage_auto_backup',
        'wp' => 'wordpress.manage_config',
        'wp-cli' => 'wordpress.manage_config',
        'staging' => 'general.create_staging',
        'push' => 'general.push_to_live',
        'clone' => 'general.copy_instance',
        'usage' => 'general.view_reports',
        'metrics' => 'general.view_reports',
        'bandwidth' => 'general.view_reports',
        'monitoring' => 'general.view_reports',
        'mysqldatabases' => 'hosting.manage_mysql',
        'mysqlusers' => 'hosting.manage_mysql',
        'mysqlprivileges' => 'hosting.manage_mysql',
        'ftpaccounts' => 'hosting.manage_ftp',
        'sftpaccounts' => 'hosting.manage_sftp',
        'cronjobs' => 'hosting.manage_cron',
        'sslcertificates' => 'hosting.manage_ssl',
        'domainacme' => 'hosting.manage_ssl',
        'domainphp' => 'hosting.change_php_version',
        // `domain_php_directives_set` ({@see \PanelAlpha\ClientArea\UserApi\Tools\McpTool::area()}).
        'php-settings' => 'hosting.manage_php_settings',
        'domainlogfiles' => 'general.view_webserver_logs',
        'appusers' => 'general.manage_users',
        'deploy' => 'general.redeploy',
        'wpcli' => 'wordpress.manage_config',
        // A tunnel is a lasting public name for a domain, so it is changed like one.
        'tunnels' => 'hosting.manage_domains',
        'preview' => 'general.preview_instance',
        'site-protection' => 'wordpress.manage_security',
        'cloudflare-tunnel' => 'hosting.manage_domains',
        // Client Area areas without an Engine path of their own: the panel's
        // own tools name them (UserApi\Tools).
        'change-domain' => 'general.change_domain',
        'project-delete' => 'general.delete_instance',
        'labels' => 'general.manage_labels',
        'limits' => 'general.manage_limits',
        'php-logs' => 'general.view_php_logs',
        'push-to-staging' => 'general.push_to_staging',
        'thumbnail' => 'general.refresh_thumbnail',
        'collaboration' => 'general.collaboration',
        'wp-auto-update' => 'wordpress.manage_auto_update',
        'wp-cache' => 'wordpress.clear_cache',
        'wp-core' => 'wordpress.update',
        'wp-debug' => 'wordpress.manage_debug_mode',
        'wp-edge-cache' => 'wordpress.manage_edge_cache',
        'wp-indexing' => 'wordpress.manage_search_engine_indexing',
        'wp-logs' => 'wordpress.view_logs',
        'wp-maintenance' => 'wordpress.manage_maintenance_mode',
        'wp-mcp' => 'wordpress.manage_mcp',
        'wp-plugins' => 'wordpress.manage_plugins',
        'wp-site-name' => 'wordpress.update_site_name',
        'wp-themes' => 'wordpress.manage_themes',
        'wp-users' => 'wordpress.manage_users',
        'cloudflare' => 'wordpress.manage_cloudflare',
        // The paid product's report provider tag opt-out (Privileges::REPORT_PROVIDER).
        'report-tag' => 'general.manage_reporting',
        'shared-access' => 'general.manage_shared_access',
        'wp-sso' => 'wordpress.create_sso_link',
        'phpmyadmin' => 'hosting.phpmyadmin_sso',
    ];

    /**
     * Areas only the project's owner changes, never a share: the site's
     * password, the Engine's settings of how the project is hosted, the
     * project's entries in the Engine's secret vault (`secretvault`), and
     * (Free) the project's resources, overlay and suspension. {@see allows()} gives every area
     * this map does not name to the owner alone; a tool names one of these to
     * say so on purpose.
     *
     * @var list<string>
     */
    public const array OWNER_AREAS = ['site-password', 'project-settings', 'secretvault', 'resources', 'overlay', 'suspension'];

    /**
     * REST reads that hand out a credential, a project's content, or a hosting
     * list whose Client Area page needs its privilege (the cron jobs, as the
     * databases and the FTP and SFTP accounts). The domains stay a plain read:
     * the names are public and a view-only share reads what hangs below them
     * (tunnels, certificates).
     *
     * @var list<string>
     */
    public const array SECRET_AREAS = [
        'env-vars',
        'app-credentials',
        'files',
        'mysql',
        'ftp-accounts',
        'sftp-accounts',
        'ssh',
        'backups',
        'cron-jobs',
    ];

    /**
     * Engine toolsets that are one of {@see self::SECRET_AREAS} under the
     * Engine's own spelling: their reads are checked as REST's are.
     *
     * @var list<string>
     */
    public const array SECRET_TOOLSETS = [
        'mysqldatabases',
        'mysqlusers',
        'mysqlprivileges',
        'mysqlserver',
        'ftpaccounts',
        'sftpaccounts',
        'cronjobs',
    ];

    /**
     * Engine MCP tools the Engine marks `read` that hand out what the Client
     * Area masks or keeps behind a privilege, with the area whose privilege
     * they need: wp-config.php and the WordPress options unmasked, the env
     * vars (`reveal` gives their values) and a backup's files.
     *
     * @var array<string, string>
     */
    public const array SECRET_ENGINE_TOOLS = [
        'env_var_list' => 'env-vars',
        'wp_config_get' => 'wpcli',
        'wp_config_list' => 'wpcli',
        'wp_option_get' => 'wpcli',
        'wp_option_list' => 'wpcli',
        'backup_item_download' => 'backups',
    ];

    /**
     * The area and access an Engine MCP tool is checked with: its toolset (or
     * the area {@see self::SECRET_ENGINE_TOOLS} names) and the Engine's
     * access, a `read` taken as `secret` where REST would take it so.
     *
     * @return array{area: string, access: string}
     */
    public static function engineTool(string $tool, string $toolset, string $access): array
    {
        $area = self::SECRET_ENGINE_TOOLS[$tool] ?? self::areaOfToolset($toolset);
        $secret = isset(self::SECRET_ENGINE_TOOLS[$tool])
            || self::isSecretRead($area)
            || in_array($area, self::SECRET_TOOLSETS, true);

        return ['area' => $area, 'access' => $access === 'read' && $secret ? 'secret' : $access];
    }

    /**
     * The area of a REST operation's path template: the segment after
     * `/projects/{username}/`, `` for the project itself, `tasks` for a task.
     */
    public static function areaOfPath(string $template): string
    {
        if (preg_match('#^/tasks(/|$)#', $template) === 1) {
            return 'tasks';
        }

        return preg_match('#^/projects/\{[^/}]+\}/([^/{]+)#', $template, $match) === 1 ? $match[1] : '';
    }

    /**
     * The area of an MCP tool: its toolset, lowercased.
     */
    public static function areaOfToolset(string $toolset): string
    {
        return strtolower($toolset);
    }

    /**
     * Whether a REST read of this area hands out a credential or content.
     */
    public static function isSecretRead(string $area): bool
    {
        return in_array($area, self::SECRET_AREAS, true);
    }

    /**
     * The privilege the area needs for a write or a secret read; null for an
     * area only the owner writes.
     */
    public static function privilegeOf(string $area): ?string
    {
        return self::AREAS[$area] ?? null;
    }

    /**
     * @param  'read'|'write'|'secret'|string  $access  the operation's access; anything but `read` and `secret` is a write
     * @param  list<string>  $privileges  the user's privileges on the project
     * @param  bool  $owner  the user owns the project (not a share)
     */
    public static function allows(string $area, string $access, array $privileges, bool $owner): bool
    {
        if ($access === 'read') {
            return true;
        }

        $privilege = self::privilegeOf($area);
        if ($privilege === null) {
            return $owner;
        }

        return in_array($privilege, $privileges, true);
    }

    /**
     * The access a REST operation has for {@see allows()}: `secret` for a read
     * of a secret area.
     */
    public static function restAccess(string $method, string $area): string
    {
        if (strtoupper($method) !== 'GET') {
            return 'write';
        }

        return self::isSecretRead($area) ? 'secret' : 'read';
    }
}
