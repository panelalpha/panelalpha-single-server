<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\TunnelCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\TunnelDeleteTool;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectPreviewCreateTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see ApiPrivilegeMap}: a user API call on a project reaches as far as the
 * user's Client Area privileges on it. A read needs only reach, a write or a
 * secret read the area's privilege, and an area the map does not name is the
 * owner's alone.
 */
class ApiPrivilegeMapTest extends TestCase
{
    /** The old `view_only` role's privileges. */
    private const array VIEW_ONLY = ['general.view_logs', 'general.view_reports', 'general.preview_instance'];

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function paths(): array
    {
        return [
            'the project itself' => ['/projects/{username}', ''],
            'a collection' => ['/projects/{username}/domains', 'domains'],
            'below a collection' => ['/projects/{username}/domains/{domain}/ssl', 'domains'],
            'a one-off action' => ['/projects/{username}/git/pull', 'git'],
            'a task' => ['/tasks/{id}/logs', 'tasks'],
            'outside a project' => ['/system/info', ''],
        ];
    }

    #[DataProvider('paths')]
    public function test_the_area_of_a_path_is_the_segment_after_the_project(string $template, string $area): void
    {
        $this->assertSame($area, ApiPrivilegeMap::areaOfPath($template));
    }

    public function test_a_read_needs_only_reach(): void
    {
        $this->assertTrue(ApiPrivilegeMap::allows('php', 'read', [], false));
        $this->assertTrue(ApiPrivilegeMap::allows('', 'read', self::VIEW_ONLY, false));
        $this->assertTrue(ApiPrivilegeMap::allows('php', 'read', [], true));
    }

    public function test_a_write_or_a_secret_read_needs_the_areas_privilege(): void
    {
        $this->assertFalse(ApiPrivilegeMap::allows('domains', 'write', self::VIEW_ONLY, false));
        $this->assertTrue(ApiPrivilegeMap::allows('domains', 'write', ['hosting.manage_domains'], false));
        $this->assertFalse(ApiPrivilegeMap::allows('env-vars', 'secret', self::VIEW_ONLY, false));
        $this->assertTrue(ApiPrivilegeMap::allows('env-vars', 'secret', ['hosting.manage_env_file'], false));
        $this->assertFalse(ApiPrivilegeMap::allows('domains', 'write', [], true));
    }

    /**
     * `PUT /projects/{id}/php/custom-ini-settings` (php_ini_set) needs the privilege of the PHP settings page,
     * which saves the same settings.
     */
    public function test_the_custom_php_settings_need_the_php_settings_pages_privilege(): void
    {
        $this->assertTrue(ApiPrivilegeMap::allows('php', 'write', ['hosting.manage_php_settings'], true));
        $this->assertFalse(ApiPrivilegeMap::allows('php', 'write', ['hosting.change_php_version'], false));
    }

    /**
     * A tunnel made or removed on a domain is a lasting public name, unlike the
     * Preview's, so the view-only and developer roles (which hold the preview
     * privilege) cannot add or remove one.
     */
    public function test_a_domain_tunnel_needs_the_domains_privilege_and_the_preview_only_its_own(): void
    {
        $developer = [...self::VIEW_ONLY, 'general.manage_git', 'general.redeploy'];
        foreach ([TunnelCreateTool::class, TunnelDeleteTool::class] as $tool) {
            $this->assertFalse(ApiPrivilegeMap::allows($tool::area(), $tool::ACCESS, self::VIEW_ONLY, false), $tool);
            $this->assertFalse(ApiPrivilegeMap::allows($tool::area(), $tool::ACCESS, $developer, false), $tool);
            $this->assertTrue(ApiPrivilegeMap::allows($tool::area(), $tool::ACCESS, ['hosting.manage_domains'], false), $tool);
        }
        $this->assertTrue(ApiPrivilegeMap::allows(ProjectPreviewCreateTool::area(), ProjectPreviewCreateTool::ACCESS, self::VIEW_ONLY, false));
        $this->assertFalse(ApiPrivilegeMap::allows(ProjectPreviewCreateTool::area(), ProjectPreviewCreateTool::ACCESS, ['hosting.manage_domains'], false));
        $this->assertSame('hosting.manage_domains', ApiPrivilegeMap::privilegeOf(ApiPrivilegeMap::engineTool('tunnel_create', 'tunnels', 'write')['area']));
    }

    public function test_an_area_the_map_does_not_name_is_written_only_by_the_owner(): void
    {
        $this->assertTrue(ApiPrivilegeMap::allows('', 'write', [], true));
        $this->assertFalse(ApiPrivilegeMap::allows('', 'write', Privileges::ALL, false));
        $this->assertFalse(ApiPrivilegeMap::allows('overlay', 'write', Privileges::ALL, false));
    }

    public function test_a_rest_get_of_a_secret_area_is_a_secret_read(): void
    {
        $this->assertSame('secret', ApiPrivilegeMap::restAccess('GET', 'env-vars'));
        $this->assertSame('secret', ApiPrivilegeMap::restAccess('GET', 'files'));
        $this->assertSame('read', ApiPrivilegeMap::restAccess('GET', 'php'));
        // The hosting lists a view-only share must not read: the Client Area
        // shows them only behind their page's privilege.
        foreach (['mysql', 'ftp-accounts', 'sftp-accounts', 'cron-jobs'] as $area) {
            $this->assertSame('secret', ApiPrivilegeMap::restAccess('GET', $area), $area);
            $this->assertFalse(ApiPrivilegeMap::allows($area, 'secret', self::VIEW_ONLY, false), $area);
        }
        $this->assertTrue(ApiPrivilegeMap::allows('cron-jobs', 'secret', ['hosting.manage_cron'], false));
        $this->assertSame('read', ApiPrivilegeMap::restAccess('GET', 'domains'));
        $this->assertSame('write', ApiPrivilegeMap::restAccess('DELETE', 'domains'));
        $this->assertSame('write', ApiPrivilegeMap::restAccess('post', 'domains'));
    }

    public function test_an_engine_tools_read_of_a_secret_is_a_secret_read(): void
    {
        $this->assertSame(['area' => 'domains', 'access' => 'read'], ApiPrivilegeMap::engineTool('domain_list', 'domains', 'read'));
        $this->assertSame(['area' => 'cronjobs', 'access' => 'secret'], ApiPrivilegeMap::engineTool('cron_job_list', 'cronjobs', 'read'));
        $this->assertSame(['area' => 'php', 'access' => 'read'], ApiPrivilegeMap::engineTool('php_version_list', 'php', 'read'));
        $this->assertSame(['area' => 'files', 'access' => 'secret'], ApiPrivilegeMap::engineTool('file_stat', 'files', 'read'));
        $this->assertSame(['area' => 'mysqlusers', 'access' => 'secret'], ApiPrivilegeMap::engineTool('mysql_user_get', 'mysqlusers', 'read'));
        $this->assertSame(['area' => 'env-vars', 'access' => 'secret'], ApiPrivilegeMap::engineTool('env_var_list', 'projects', 'read'));
        $this->assertSame(['area' => 'wpcli', 'access' => 'secret'], ApiPrivilegeMap::engineTool('wp_option_get', 'wpcli', 'read'));
        $this->assertSame(['area' => 'wpcli', 'access' => 'read'], ApiPrivilegeMap::engineTool('wp_plugin_list', 'wpcli', 'read'));
        $this->assertSame(['area' => 'files', 'access' => 'write'], ApiPrivilegeMap::engineTool('file_chmod', 'files', 'write'));

        $this->assertFalse(ApiPrivilegeMap::allows('wpcli', ApiPrivilegeMap::engineTool('wp_config_get', 'wpcli', 'read')['access'], self::VIEW_ONLY, false));
        $this->assertTrue(ApiPrivilegeMap::allows('wpcli', ApiPrivilegeMap::engineTool('wp_config_get', 'wpcli', 'read')['access'], ['wordpress.manage_config'], false));
    }

    public function test_every_mapped_privilege_is_one_the_client_area_knows(): void
    {
        $known = [...Privileges::ALL, ...Privileges::PAID];
        foreach (ApiPrivilegeMap::AREAS as $area => $privilege) {
            $this->assertContains($privilege, $known, "The {$area} area names an unknown privilege.");
        }
        foreach (ApiPrivilegeMap::SECRET_ENGINE_TOOLS as $tool => $area) {
            $this->assertArrayHasKey($area, ApiPrivilegeMap::AREAS, "{$tool} needs an area with a privilege.");
        }
        foreach (ApiPrivilegeMap::SECRET_AREAS as $area) {
            $this->assertArrayHasKey($area, ApiPrivilegeMap::AREAS, "The secret {$area} area needs a privilege.");
        }
    }

    public function test_an_mcp_toolset_is_its_own_area(): void
    {
        $this->assertSame('mysqldatabases', ApiPrivilegeMap::areaOfToolset('MySQLDatabases'));
        $this->assertSame('hosting.manage_mysql', ApiPrivilegeMap::privilegeOf('mysqldatabases'));
    }
}
