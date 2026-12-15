<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ApiKeys\ExpiresIn;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A token lifetime that ends past the year 9999 is a 422 and nothing is
 * stored; a key stored with such an expiry before the cap does not break
 * the owner's key list, its revocation or its deletion. The panel's MCP server
 * refuses a message that is not JSON-RPC 2.0 and a protocol version header it
 * never offered, and answers a method other than POST on `/mcp` in JSON.
 */
final class UserApiTokenLifetimeAndMcpTransportTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_a_lifetime_past_the_year_9999_is_a_422_and_stores_nothing(): void
    {
        $this->actingAs($this->owner);

        foreach (['999999999999999h', '999999999999999w', '9999999d'] as $lifetime) {
            foreach (['rest', 'mcp'] as $kind) {
                // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
                $this->postJson('/api/user-api/tokens', ['kind' => $kind, 'name' => 'CI', 'expires_in' => $lifetime])
                    ->assertStatus(422)
                    // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the field error shows)
                    ->assertJsonValidationErrors(['expires_in' => ExpiresIn::TOO_LONG]);
            }
        }
        $this->assertSame(0, UserApiToken::query()->count());

        // A long lifetime that still fits is kept as given.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $made = $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI', 'expires_in' => '52000w'])->assertCreated();
        $this->assertStringStartsWith(now()->addWeeks(52000)->format('Y-m-d'), (string) $made->json('data.expires_at'));
    }

    public function test_a_key_stored_with_an_unreadable_expiry_is_listed_revoked_and_deleted(): void
    {
        $this->actingAs($this->owner);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $id = (int) $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'poisoned'])->assertCreated()->json('data.id');
        // What a lifetime of 999999999999999h stored before the cap.
        DB::table('personal_access_tokens')->where('id', $id)->update(['expires_at' => '114079460651-06-17 23:36:28']);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:142 (new: Settings → API calls the user token routes; its SPA is built against them)
        $listed = $this->getJson('/api/user-api/tokens?kind=rest')
            ->assertOk();
        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27 (new: the API tab lists the keys)
        $listed->assertJsonPath('data.0.id', $id);
        $this->assertNull($listed->json('data.0.expires_at'));

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:174 (new: Settings → API calls the user token routes; its SPA is built against them)
        $revoked = $this->putJson("/api/user-api/tokens/{$id}/revoke")->assertOk();
        $this->assertNotNull($revoked->json('data.revoked_at'));

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:179 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->deleteJson("/api/user-api/tokens/{$id}")->assertOk();
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_an_expired_key_does_not_count_against_the_most_keys_of_a_kind(): void
    {
        $this->actingAs($this->owner);
        $ids = [];
        for ($i = 1; $i <= UserApiTokens::MAX_PER_KIND; $i++) {
            // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
            $ids[] = (int) $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'k'.$i])->assertCreated()->json('data.id');
        }
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'full'])->assertStatus(422);

        DB::table('personal_access_tokens')->where('id', $ids[0])->update(['expires_at' => now()->subMinute()]);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'after expiry'])->assertCreated();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'full again'])->assertStatus(422);
    }

    public function test_a_message_that_is_not_json_rpc_2_is_refused(): void
    {
        $key = $this->mcpKey();

        foreach (['1.0', null, 2.0] as $version) {
            $message = ['id' => 7, 'method' => 'tools/list', ...($version === null ? [] : ['jsonrpc' => $version])];
            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $answer = $this->postJson('/mcp', $message, ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream'])
                ->assertStatus(400);
            $this->assertSame(-32600, $answer->json('error.code'));
            $this->assertSame(7, $answer->json('id'));
        }
    }

    public function test_a_protocol_version_the_server_never_offered_is_a_400(): void
    {
        $key = $this->mcpKey();
        $headers = ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream'];

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $refused = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [...$headers, 'MCP-Protocol-Version' => '1999-01-01'])
            ->assertStatus(400);
        $this->assertSame(-32600, $refused->json('error.code'));

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], [...$headers, 'MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $headers)->assertOk();
        // Initialize negotiates in its body, whatever the header names.
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'initialize', 'params' => ['protocolVersion' => '2099-01-01']], [...$headers, 'MCP-Protocol-Version' => '2099-01-01'])
            ->assertOk();
    }

    public function test_a_method_other_than_post_on_mcp_is_a_json_405(): void
    {
        $key = $this->mcpKey();

        foreach (['GET', 'PUT'] as $method) {
            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $response = $this->call($method, '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key]);
            $response->assertStatus(405);
            $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        }
    }

    private function mcpKey(): string
    {
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $created = $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the API tab shows the key once)
        return (string) $created->json('data.plain_text_token');
    }
}
