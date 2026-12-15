<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Connect AI (MCP tokens): a new token is the user's MCP key; the Engine
 * MCP tokens made before are listed, revoked and deleted on their Engine.
 *
 * CA: `apis/Api.js:120-124` (`Api.mcp.*`); token list reads `response.data.data`
 * (`McpTokensSection.vue:231`), create reads `response.data.data.plain_text_token`
 * (`McpTokenCreateModal.vue:143-144`). The Connect AI server URL is built
 * client-side (`ConnectAi.vue:150-153`).
 *
 * Engine: `core/routes/api.php:91-97`; token shapes in
 * `core/app/Http/Controllers/McpTokenController.php:13-57`.
 *
 * Old: `packages/api/routes/api.php:746-750`,
 * `packages/api/app/Http/Controllers/User/McpTokenController.php:20-109`.
 */
class McpTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
    }

    /**
     * The panel shows, revokes and deletes only the tokens it
     * recorded for the user, so a test of those routes owns its token first.
     */
    private function ownedToken(User $user, int $engineTokenId): McpToken
    {
        return McpToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => 'Claude',
        ]);
    }

    public function test_mcp_tokens_are_listed_from_the_engine(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->ownedToken($user, 5);
        // Engine: core/app/Http/Controllers/McpTokenController.php:35 -> index()
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => [
            ['id' => 5, 'name' => 'Claude', 'last_used_at' => null, 'revoked_at' => null, 'created_at' => '2026-10-11T00:00:00+00:00'],
        ]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $response = $this->actingAs($user)->getJson('/api/mcp-tokens');

        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27
        $response->assertOk()
            ->assertJsonPath('data.0.id', 5)
            ->assertJsonPath('data.0.name', 'Claude');
    }

    public function test_mcp_token_creation_returns_the_plain_text_token(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $response = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex']);

        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:29
        $response->assertStatus(201)->assertJsonPath('data.name', 'Codex');
        $this->assertMatchesRegularExpression('/^\d+\|[A-Za-z0-9]{48}$/', (string) $response->json('data.plain_text_token'));
        // A new token is the user's MCP key, on no Engine.
        $this->assertArrayNotHasKey('engine_id', (array) $response->json('data'));
        Http::assertNothingSent();
    }

    public function test_no_token_is_made_while_mcp_is_off_for_the_user(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $policy = Mockery::mock(UserApiPolicy::class);
        $policy->shouldReceive('enabled')->andReturnUsing(static fn ($who, string $kind): bool => $kind !== UserApiKind::MCP);
        $policy->shouldReceive('enabledForProject', 'enabledForService')->andReturnUsing(static fn ($who, $on, string $kind): bool => $kind !== UserApiKind::MCP);
        $policy->shouldReceive('active')->andReturn(true);
        $policy->shouldReceive('refusal')->andReturnUsing(static fn ($who, string $kind): ?string => $kind === UserApiKind::MCP ? 'MCP is turned off for this plan.' : null);
        $this->app->instance(UserApiPolicy::class, $policy);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (the CA shows the refusal's `message`)
        $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])
            ->assertForbidden()
            ->assertJsonPath('message', 'MCP is not available to your account.');
        $this->assertSame(0, UserApiToken::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_new_token_is_a_key_reaching_every_project_of_the_user(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $id = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertStatus(201)->json('data.id');

        $key = UserApiToken::query()->findOrFail($id);
        $this->assertSame([$user->id, UserApiKind::MCP, null, null, null], [$key->user_id, $key->kind, $key->projects, $key->permissions, $key->oauth_client_id]);
        $this->assertSame(0, McpToken::query()->count());
    }

    public function test_a_tool_no_key_reaches_is_refused(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/McpTokenController.php:182 -> commands()
        Http::fake(['engine.example.com/api/mcp-tokens/commands' => Http::response(['data' => [
            ['name' => 'system_info', 'toolset' => 'system', 'access' => 'read', 'deletes' => false, 'project_scoped' => false],
        ]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $this->actingAs(User::factory()->create())
            ->postJson('/api/mcp-tokens', ['name' => 'Codex', 'commands' => ['project_list', 'no_such_tool']])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (new: the error under the tool picker)
            ->assertJsonValidationErrors('commands');
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_mcp_token_revocation_is_proxied(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->ownedToken($user, 5);
        // Engine: core/app/Http/Controllers/McpTokenController.php:140-146 -> revoke()
        Http::fake(['engine.example.com/api/mcp-tokens/5/revoke' => Http::response(['data' => [
            'id' => 5, 'name' => 'Claude', 'last_used_at' => null,
            'revoked_at' => '2026-10-11T01:00:00+00:00', 'created_at' => '2026-10-11T00:00:00+00:00',
        ]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
        $response = $this->actingAs($user)->putJson('/api/mcp-tokens/5/revoke');

        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:36
        $response->assertOk()->assertJsonPath('data.revoked_at', '2026-10-11T01:00:00+00:00');
    }

    public function test_mcp_token_deletion_is_proxied(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->ownedToken($user, 5);
        // Engine: core/app/Http/Controllers/McpTokenController.php:148-154 -> destroy()
        Http::fake(['engine.example.com/api/mcp-tokens/5' => Http::response(['data' => ['id' => 5]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($user)->deleteJson('/api/mcp-tokens/5')->assertOk();

        Http::assertSent(static fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/mcp-tokens/5'));
    }

    /**
     * A deleted token keeps its row (soft-deleted) so its calls stay in
     * the log, but it is gone from the token list and the `/mcp` gatekeeper.
     */
    public function test_a_deleted_token_keeps_its_row_but_is_gone_everywhere_else(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->ownedToken($user, 5);
        Http::fake([
            // Engine: core/app/Http/Controllers/McpTokenController.php:148-154 -> destroy()
            'engine.example.com/api/mcp-tokens/5' => Http::response(['data' => ['id' => 5]]),
            // Engine: core/app/Http/Controllers/McpTokenController.php:35 -> index() (the deleted token is no longer listed)
            'engine.example.com/api/mcp-tokens' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($user)->deleteJson('/api/mcp-tokens/5')->assertOk();

        $this->assertSoftDeleted('mcp_tokens', ['engine_token_id' => 5]);
        $this->assertFalse(app(\PanelAlpha\ClientArea\Mcp\McpGate::class)->admits('5|secret', 1));
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $list = $this->actingAs($user)->getJson('/api/mcp-tokens')->assertOk();
        // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57 (data)
        $list->assertExactJson(['data' => []]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mcpRoutes(): array
    {
        return [
            'tokens.index' => ['GET', '/api/mcp-tokens'],
            'tokens.store' => ['POST', '/api/mcp-tokens'],
            'tokens.revoke' => ['PUT', '/api/mcp-tokens/5/revoke'],
            'tokens.destroy' => ['DELETE', '/api/mcp-tokens/5'],
        ];
    }

    #[DataProvider('mcpRoutes')]
    public function test_mcp_routes_require_authentication(string $method, string $uri): void
    {
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $this->json($method, $uri)->assertUnauthorized();
    }

    public function test_mcp_token_creation_validates_the_name(): void
    {
        $this->configureEngine();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $this->actingAs(User::factory()->create())
            ->postJson('/api/mcp-tokens', [])
            ->assertStatus(422);
    }

    public function test_mcp_proxy_reports_a_down_engine(): void
    {
        $this->configureEngine();
        Http::fake(['engine.example.com/*' => fn () => throw new ConnectionException('down')]);
        $user = User::factory()->create();
        $this->ownedToken($user, 5);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $this->actingAs($user)->getJson('/api/mcp-tokens')->assertStatus(503);
    }

    public function test_mcp_proxy_maps_an_engine_5xx_to_502(): void
    {
        $this->configureEngine();
        // Defensive (not an Engine shape): any Engine transport failure body
        Http::fake(['engine.example.com/*' => Http::response(['message' => 'boom'], 500)]);
        $user = User::factory()->create();
        $this->ownedToken($user, 5);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $this->actingAs($user)->getJson('/api/mcp-tokens')->assertStatus(502);
    }

    public function test_home_exposes_the_panel_mcp_url_never_the_engine_port(): void
    {
        // The Engine's own address refuses a client token, so it must never
        // reach the client.
        $this->configureEngine();
        Setting::set('userapp.url', 'https://panel.example.com/');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->actingAs(User::factory()->create())->getJson('/api/home');

        // The panel's own `/mcp` (McpProxyController) on the panel's public
        // origin, the same one its other links use.
        $response->assertOk();
        $this->assertSame('https://panel.example.com/mcp', $response->json('app.mcp_url'));
        $this->assertStringNotContainsString('engine.example.com', (string) $response->json('app.mcp_url'));
        $this->assertStringNotContainsString(':2011', (string) $response->json('app.mcp_url'));
    }

    public function test_home_mcp_url_falls_back_to_the_app_url(): void
    {
        $this->configureEngine();
        config(['app.url' => 'https://app.example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->actingAs(User::factory()->create())->getJson('/api/home');

        $response->assertOk();
        $this->assertSame('https://app.example.com/mcp', $response->json('app.mcp_url'));
    }

    public function test_home_never_exposes_the_engine_mcp_override(): void
    {
        // The `engine-mcp-url` setting (mapped onto `client-area.mcp_url`) is
        // where the panel's proxy forwards to; clients still get the panel's
        // own `/mcp`.
        $this->configureEngine();
        Setting::set('userapp.url', 'https://panel.example.com');
        config(['client-area.mcp_url' => 'https://engine.example.com:2011/mcp']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->actingAs(User::factory()->create())->getJson('/api/home');

        $response->assertOk();
        $this->assertSame('https://panel.example.com/mcp', $response->json('app.mcp_url'));
    }

    public function test_mcp_token_mutations_log_the_old_activity_names(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $id = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertStatus(201)->json('data.id');
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
        $this->actingAs($user)->putJson("/api/mcp-tokens/{$id}/revoke")->assertOk();
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($user)->deleteJson("/api/mcp-tokens/{$id}")->assertOk();

        // The old panel's LogRequests wrote the route name
        // (packages/api/routes/api.php:750-752).
        foreach (['user.mcp.tokens.store', 'user.mcp.tokens.revoke', 'user.mcp.tokens.destroy'] as $action) {
            $this->assertDatabaseHas('activity_logs', ['action' => $action]);
        }
    }

    public function test_the_list_asks_no_engine_for_a_user_with_only_keys(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertStatus(201);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $listed = $this->actingAs($user)->getJson('/api/mcp-tokens')->assertOk();

        // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $this->assertSame(['Codex'], array_column((array) $listed->json('data'), 'name'));
        Http::assertNothingSent();
    }

    public function test_mcp_resolves_the_default_engine_through_the_contract(): void
    {
        // Panel-wide MCP routes must ask the resolver for the Engines instead
        // of hard-coding DEFAULT_ID in the core package. A hard-coded id
        // reaches forEngine(DEFAULT_ID) and this expectation fails.
        $client = new EngineClient(new EngineConnection(7, self::ENGINE, '1|test-token'));
        $resolver = Mockery::mock(EngineResolver::class);
        $resolver->shouldReceive('defaultEngineId')->andReturn(7);
        // The list reads the Engines the user's tokens are recorded on.
        $resolver->shouldReceive('engineIds')->andReturn([7]);
        $resolver->shouldReceive('forEngine')->once()->with(7)->andReturn($client);
        $this->app->instance(EngineResolver::class, $resolver);
        $user = User::factory()->create();
        McpToken::query()->create(['user_id' => $user->id, 'engine_id' => 7, 'engine_token_id' => 5, 'name' => 'Claude']);

        // Engine: core/app/Http/Controllers/McpTokenController.php:35 -> index()
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $this->actingAs($user)->getJson('/api/mcp-tokens')->assertOk();
    }
}
