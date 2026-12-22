<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\Community\Mcp\Tools\ServerBackupSettingsGetTool;
use PanelAlpha\Community\Mcp\Tools\ServerBackupSettingsSetTool;
use PanelAlpha\Community\Mcp\Tools\ServerMcpTools;
use PanelAlpha\Community\Mcp\Tools\ServerSitesBaseDomainSetTool;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Free owner's server management as MCP tools ({@see ServerMcpTools}):
 * the community package adds them to the catalogue, and each runs its
 * `/api/community/*` route as the owner.
 */
final class ServerMcpToolsTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    public function test_the_free_edition_adds_the_server_tools(): void
    {
        $catalogue = app(McpToolCatalogue::class);

        foreach (ServerMcpTools::TOOLS as $class) {
            $this->assertSame($class, $catalogue->classOf($class::NAME));
        }
        $this->assertArrayHasKey('community.hub.disconnect', $catalogue->excludedRoutes());
    }

    /**
     * Suspending a project, the server metrics and a domain's Cloudflare CDN
     * are a paid edition's: the Free edition registers no tool for the first
     * two and takes the Client Area's CDN tools out, so none has a route.
     */
    public function test_the_free_edition_offers_none_of_the_paid_editions_tools(): void
    {
        $catalogue = app(McpToolCatalogue::class);
        $paid = [
            ProjectToolRoutes::NAME_PREFIX => ['project_suspend', 'project_unsuspend', 'cdn_get', 'cdn_purge', 'cdn_security_level_set'],
            ProjectToolRoutes::SERVER_NAME_PREFIX => ['metrics_current', 'metrics_history', 'metrics_last_12_hours', 'metrics_last_5_minutes', 'metrics_last_hour', 'metrics_last_hour_averages'],
        ];

        foreach ($paid as $prefix => $names) {
            foreach ($names as $name) {
                $this->assertNull($catalogue->classOf($name), $name);
                $this->assertFalse(Route::has($prefix.$name), $name);
            }
        }
        $this->assertArrayNotHasKey('metrics_latest', $catalogue->duplicates());
        $this->assertSame(403, $catalogue->refusal('project_suspend')->status);
        $this->assertSame(403, $catalogue->refusal('metrics_current')->status);
        $this->assertSame(404, $catalogue->refusal('cdn_get')->status);
        // The server's other tools stay the Free owner's.
        $this->assertNotNull($catalogue->classOf('firewall_status'));
        $this->assertNotNull($catalogue->classOf('project_overlay_set'));
    }

    public function test_the_backup_schedule_is_read_and_set_through_its_routes(): void
    {
        $this->configureEngine();
        Http::preventStrayRequests();
        Http::fake([
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index, no container yet
            'engine.example.com/api/backup-containers*' => Http::response(['data' => []]),
        ]);
        $owner = User::factory()->create();
        $token = UserApiToken::query()->findOrFail(app(ApiKeys::class)->issue($owner, 'Claude', Abilities::build([Abilities::MCP]))['key']->id);
        $schedule = ['auto_enable' => true, 'frequency' => 'weekly', 'hour' => 3, 'day_of_week' => 1, 'day_of_month' => 1, 'keep_last' => 7];

        $set = app(ServerBackupSettingsSetTool::class)->answer(new McpToolCall($owner, $token, $schedule));
        $read = app(ServerBackupSettingsGetTool::class)->answer(new McpToolCall($owner, $token, []));

        $this->assertSame($schedule, $set->data['defaults']);
        $this->assertSame($schedule, $read->data['defaults']);
        $this->assertSame('weekly', app(PanelSettings::class)->get('userapp.backups.frequency'));

        try {
            app(ServerBackupSettingsSetTool::class)->answer(new McpToolCall($owner, $token, [...$schedule, 'hour' => 24]));
            $this->fail('An hour out of range is refused.');
        } catch (UserApiRefusal $refusal) {
            $this->assertSame(422, $refusal->status);
            $this->assertStringContainsString('hour', strtolower($refusal->getMessage()));
        }
    }

    public function test_null_clears_the_sites_base_domain_as_the_tool_says(): void
    {
        $this->configureEngine();
        Http::preventStrayRequests();
        $sent = [];
        Http::fake(static function (Request $request) use (&$sent) {
            if (str_ends_with($request->url(), '/system/ssl-config')) {
                $sent[] = $request->data();

                // Engine: core/app/Http/Controllers/SystemController.php:263 -> updateSslConfig, {data: sslConfig()}
                return Http::response(['data' => ['issuer' => 'self_signed', 'sites_base_domain' => null]]);
            }

            // Engine: core/app/Http/Controllers/SystemController.php:45 -> info
            return Http::response(['data' => ['sites_base_domain' => null]]);
        });
        $owner = User::factory()->create();
        $token = UserApiToken::query()->findOrFail(app(ApiKeys::class)->issue($owner, 'Claude', Abilities::build([Abilities::MCP]))['key']->id);

        $answer = app(ServerSitesBaseDomainSetTool::class)->answer(new McpToolCall($owner, $token, ['sites_base_domain' => null]));

        $this->assertSame([['sites_base_domain' => '']], $sent);
        $this->assertNull($answer->data['sites_base_domain']);

        // Left out, it is still a missing argument.
        try {
            app(ServerSitesBaseDomainSetTool::class)->answer(new McpToolCall($owner, $token, []));
            $this->fail('A missing argument was taken.');
        } catch (UserApiRefusal $refusal) {
            $this->assertSame(422, $refusal->status);
            $this->assertSame('Pass `sites_base_domain` to call server_sites_base_domain_set.', $refusal->getMessage());
        }
        $this->assertCount(1, $sent);
    }
}
