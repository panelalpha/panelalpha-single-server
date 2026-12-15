<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The SSL provider list and the whole-Engine metrics. The metrics are the
 * Community panel's "My Server" Usage page and `server_metrics` tool: its
 * owner administers the server. A paid edition's client and a multi-server
 * edition get 404 (the Pro suite's `ServerMetricsTest`).
 *
 * @see packages/client-area/src/views/hosting/UsageCard.vue:182, GraphsCard.vue:213 – the CA call sites
 * @see Engine core/routes/api.php:462-466 (metrics/*), 401-405 (proxy-rules)
 */
class MetricsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->configureEngine();
    }

    public function test_ssl_offer_lists_lets_encrypt(): void
    {
        $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:111
            ->getJson('/api/ssl-offer')
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:37
            ->assertJsonPath('data.0.id', 1)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/ssl-edit-modal.ts:16
            ->assertJsonPath('data.0.name', "Let's Encrypt");
    }

    public function test_current_metrics_proxy_the_engine(): void
    {
        // Engine: core/app/Http/Controllers/ServerMetricsController.php:35 -> current()
        Http::fake(['engine.example.com/api/metrics/current' => Http::response(['data' => [
            'cpu_usage_percent' => 12.5,
            'ram_usage_percent' => 40.0,
            'ram_used' => 4194304,
            'ram_total' => 8388608,
            'disk_usage_percent' => 55.0,
            'disk_used' => 10737418240,
            'disk_total' => 21474836480,
        ]])]);

        $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:44
            ->getJson('/api/server/metrics/current')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:84
            ->assertJsonPath('data.cpu_usage_percent', 12.5)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:88
            ->assertJsonPath('data.ram_usage_percent', 40)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:87
            ->assertJsonPath('data.ram_used', 4194304)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:85
            ->assertJsonPath('data.ram_total', 8388608)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:92
            ->assertJsonPath('data.disk_usage_percent', 55)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:91
            ->assertJsonPath('data.disk_used', 10737418240)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:89
            ->assertJsonPath('data.disk_total', 21474836480);
    }

    public function test_period_metrics_map_to_the_engine_paths(): void
    {
        // Engine: core/app/Http/Controllers/ServerMetricsController.php:137 -> last5Minutes();
        // the bucket-list envelope is built at :196-222.
        Http::fake(['engine.example.com/api/metrics/last-5-minutes' => Http::response(['data' => [
            ['period' => '2026-10-11 10:00:00', 'cpu_percent' => 12.5, 'ram_percent' => 40.0, 'disk_read_bps' => 1024],
        ]])]);

        $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:50
            ->getJson('/api/server/metrics/last-5-minutes')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:50
            ->assertJsonPath('data.0.period', '2026-10-11 10:00:00')
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:102
            ->assertJsonPath('data.0.cpu_percent', 12.5)
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:103
            ->assertJsonPath('data.0.disk_read_bps', 1024);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/metrics/last-5-minutes'));
    }

    public function test_an_unknown_period_is_404(): void
    {
        $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:50
            ->getJson('/api/server/metrics/forever')
            ->assertNotFound();
    }

    /**
     * The server is the single-server editions' (old
     * `ServerController::getMetricsByPeriod()`, 404 unless
     * `SystemSetting::isAppSingleServer()`); a multi-server edition has none.
     */
    public function test_a_multi_server_edition_answers_404_without_an_engine_call(): void
    {
        $this->configureEngine();
        Http::fake();
        $this->app->instance(PanelEdition::class, new class implements PanelEdition
        {
            public function edition(): string
            {
                return self::MULTI_SERVER;
            }
        });

        $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:44
            ->getJson('/api/server/metrics/current')
            ->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * The route follows `capabilities.server_metrics`, which a paid edition
     * turns off for its clients: they share the server.
     */
    public function test_a_user_without_the_server_metrics_capability_gets_404_without_an_engine_call(): void
    {
        Http::fake();
        $this->app->instance(ClientAreaCapabilities::class, new class implements ClientAreaCapabilities
        {
            public function capabilities(?PanelUser $user, array $app): array
            {
                return [...Capability::community(), Capability::SERVER_METRICS => false];
            }
        });

        foreach (['current', 'last-5-minutes', 'last-hour', 'last-12-hours'] as $period) {
            $this->actingAs(User::factory()->create())
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:44
                ->getJson('/api/server/metrics/'.$period)
                ->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_the_server_metrics_tool_answers_the_owner(): void
    {
        // Engine: core/app/Http/Controllers/ServerMetricsController.php:35 -> current()
        Http::fake(['engine.example.com/api/metrics/current' => Http::response(['data' => ['cpu_usage_percent' => 12.5]])]);
        $user = User::factory()->create();
        config(['sanctum.stateful' => []]);
        $this->app['auth']->forgetGuards();
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        $result = $this->toolCall($key, 'server_metrics', ['period' => 'current']);

        $this->assertFalse($result['isError'] ?? true, (string) json_encode($result));
        $this->assertSame(12.5, json_decode((string) ($result['content'][0]['text'] ?? ''), true)['data']['data']['cpu_usage_percent'] ?? null);
    }

    public function test_metrics_require_authentication(): void
    {
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:44
        $this->getJson('/api/server/metrics/current')->assertUnauthorized();
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:111
        $this->getJson('/api/ssl-offer')->assertUnauthorized();
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
