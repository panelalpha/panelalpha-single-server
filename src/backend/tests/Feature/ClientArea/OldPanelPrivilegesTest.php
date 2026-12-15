<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\ReportProviderTag;
use PanelAlpha\ClientArea\Models\Application;
use Tests\TestCase;

/**
 * Every privilege of the old panel's list (old
 * `EnsureUserHasPrivilege::$privilegesList`, app/Http/Middleware/EnsureUserHasPrivilege.php:20-73,
 * and the single-server one's) is granted as the old panel granted it to a
 * project v1 can have, and the project payload carries what the Advanced
 * pages read.
 *
 * Contract:
 *  - every old privilege is in a group: granted (`ALL`, or the paid product's
 *    `PAID`), or taken from every Engine project as the old panel took it
 *    (`ENGINE_UNSUPPORTED`: no control panel to sign in to; `NOT_APPLICABLE`:
 *    WordPress Multisite needs a WP Cloud server); the report provider's
 *    `general.manage_reporting` comes with the report provider itself
 *    ({@see self::WITH_THE_REPORT_PROVIDER}), which the paid product then
 *    grants;
 *  - Community grants the Edge Cache page's privilege (the page stays hidden:
 *    no WP Cloud server), never the CDN's, the report provider's, the control
 *    panel's or Multisite's;
 *  - the payload carries `report_provider_tag_disabled` from the
 *    `ReportProviderTag` contract: false in Community, which has no report
 *    provider, and whatever the bound setting answers.
 */
class OldPanelPrivilegesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** The union of the old panel's lists (multi-server and single-server). */
    private const OLD_LIST = [
        'general.manage_labels', 'general.refresh_thumbnail', 'general.change_domain', 'general.create_staging',
        'general.push_to_live', 'general.push_to_staging', 'general.view_logs', 'general.view_php_logs',
        'general.view_webserver_logs', 'general.view_reports', 'general.manage_reporting', 'general.delete_instance',
        'general.manage_shared_access', 'general.copy_instance', 'general.preview_instance', 'general.collaboration',
        'general.manage_git', 'general.manage_cdn', 'general.redeploy', 'general.manage_users',
        'wordpress.create_sso_link', 'wordpress.update', 'wordpress.manage_auto_update', 'wordpress.manage_backups',
        'wordpress.manage_auto_backup', 'wordpress.update_site_name', 'wordpress.clear_cache',
        'wordpress.manage_maintenance_mode', 'wordpress.manage_debug_mode', 'wordpress.manage_themes',
        'wordpress.manage_plugins', 'wordpress.manage_config', 'wordpress.manage_users', 'wordpress.manage_edge_cache',
        'wordpress.manage_search_engine_indexing', 'wordpress.manage_security', 'wordpress.view_logs',
        'wordpress.view_installation_details', 'wordpress.manage_cloudflare', 'wordpress.manage_mcp',
        'wordpress.manage_multisite',
        'hosting.manage_email', 'hosting.manage_dns', 'hosting.manage_domains', 'hosting.manage_ssl', 'hosting.manage_ftp',
        'hosting.manage_sftp', 'hosting.manage_mysql', 'hosting.manage_cron', 'hosting.manage_file_manager',
        'hosting.control_panel_sso', 'hosting.phpmyadmin_sso', 'hosting.change_php_version', 'hosting.manage_php_settings',
        'hosting.manage_proxy_routing', 'hosting.manage_containers', 'hosting.manage_env_file',
    ];

    /**
     * Granted by the paid product with its report provider and tag route; no
     * edition grants it without the page it guards.
     */
    private const WITH_THE_REPORT_PROVIDER = ['general.manage_reporting'];

    public function test_every_old_privilege_is_granted_or_taken_as_the_old_panel_did(): void
    {
        $known = [...Privileges::PAID, ...Privileges::ENGINE_UNSUPPORTED, ...Privileges::NOT_APPLICABLE, ...self::WITH_THE_REPORT_PROVIDER];

        $this->assertSame([], array_values(array_diff(self::OLD_LIST, $known)), 'An old privilege no group names.');
        $this->assertSame([], array_values(array_intersect(Privileges::PAID, [...Privileges::ENGINE_UNSUPPORTED, ...Privileges::NOT_APPLICABLE])));
        $this->assertSame(['hosting.control_panel_sso'], Privileges::ENGINE_UNSUPPORTED);
        $this->assertSame(['wordpress.manage_multisite'], Privileges::NOT_APPLICABLE);
        $this->assertContains('wordpress.manage_edge_cache', Privileges::ALL);
        $this->assertNotContains('wordpress.manage_edge_cache', Privileges::WORDPRESS_ONLY);
        $this->assertSame(['general.manage_cdn'], Privileges::CDN_PROVIDER);
        $this->assertNotContains('general.manage_cdn', Privileges::ALL);
        $this->assertContains('general.manage_cdn', Privileges::PAID);
    }

    public function test_the_community_payload_grants_as_the_old_panel(): void
    {
        $this->configureEngine();
        Http::preventStrayRequests();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1'),
        ]])]);
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $application = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $payload = $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:246 (privileges), :192 (report_provider_tag_disabled, client-area master)
        $payload->assertJsonPath('data.report_provider_tag_disabled', false)
            ->assertJsonPath('data.hosting_server_type', 'panelalpha')
            ->assertJsonPath('data.cdn_enabled', false);

        $privileges = $payload->json('data.privileges');
        $this->assertIsArray($privileges);
        $this->assertContains('wordpress.manage_edge_cache', $privileges);
        $this->assertContains('wordpress.manage_mcp', $privileges);
        foreach (['general.manage_cdn', 'general.manage_reporting', 'hosting.control_panel_sso', 'wordpress.manage_multisite'] as $privilege) {
            $this->assertNotContains($privilege, $privileges, $privilege);
        }
    }

    public function test_the_payload_reads_the_tag_opt_out_from_its_contract(): void
    {
        $this->app->instance(ReportProviderTag::class, new class implements ReportProviderTag
        {
            public function disabled(Application $application): bool
            {
                return $application->engine_username === 'site1';
            }
        });
        $this->configureEngine();
        Http::preventStrayRequests();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1'),
        ]])]);
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $application = Application::query()->where('engine_username', 'site1')->firstOrFail();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:246 (report_provider_tag_disabled, client-area master)
            ->assertJsonPath('data.report_provider_tag_disabled', true);
    }
}
