<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * While the owner's REST or MCP switch is off, no key of that kind is made:
 * it would count as active and start working the moment the switch is on.
 */
final class ApiSwitchOffMakesNoKeyTest extends TestCase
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

    public function test_mcp_turned_off_makes_no_mcp_key(): void
    {
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (the CA shows the refusal's `message`)
        $this->postJson('/api/mcp-tokens', ['name' => 'k1'])
            ->assertForbidden()
            ->assertJsonPath('message', 'MCP is turned off in Settings.');
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the refusal's message)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'k2'])
            ->assertForbidden()
            ->assertJsonPath('message', 'MCP is turned off in Settings.');

        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_rest_turned_off_makes_no_rest_key_and_mcp_keys_still_are_made(): void
    {
        app(ApiAccessSwitches::class)->saveRestEnabled(false);
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the refusal's message)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'k3'])
            ->assertForbidden()
            ->assertJsonPath('message', ApiAccessSwitches::REST_OFF);
        $this->assertSame(0, UserApiToken::query()->count());

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'k4'])->assertCreated();
        $this->assertSame(['mcp'], UserApiToken::query()->get()->pluck('kind')->all());
    }
}
