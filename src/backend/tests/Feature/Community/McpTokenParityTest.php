<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Mcp\McpTokenService;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\EngineClient\EngineConnection;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Connect AI MCP tokens on a par with REST API tokens: a lifetime on create,
 * a tool list that can be changed later (any tool a key reaches; for an
 * Engine token made before, any tool its Engine offers, on the user's own
 * tokens only), and `commands` / `expires_at` in every token object.
 */
class McpTokenParityTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
    }

    /**
     * @param  list<string>|null  $commands
     */
    private function ownedMcpToken(User $user, int $engineTokenId, ?array $commands = null): McpToken
    {
        $this->mcpTokens[$engineTokenId] = self::engineToken($engineTokenId, 'Claude', ['commands' => $commands]);

        return McpToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => 'Claude',
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function connectAi(string $method, string $uri, array $body = []): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: the lifetime and the tool change)
        return $this->json($method, $uri, $body);
    }

    public function test_a_token_is_minted_with_a_lifetime_and_answers_its_expiry_and_commands(): void
    {
        $this->freezeSecond();
        $this->actingAs(User::factory()->create());

        $response = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Week', 'expires_in' => '7d', 'commands' => ['project_get']])->assertCreated();

        $expires = Carbon::now()->addDays(7)->toJSON();
        $this->assertSame($expires, $response->json('data.expires_at'));
        $this->assertSame(['project_get'], $response->json('data.commands'));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');

        $listed = $this->connectAi('GET', '/api/mcp-tokens')->assertOk()->json('data.0');
        $this->assertSame($expires, $listed['expires_at']);
        $this->assertSame(['project_get'], $listed['commands']);
    }

    public function test_a_key_may_name_the_search_pair_tools_list_offers(): void
    {
        $this->actingAs(User::factory()->create());

        // tools/list offers search_tools and execute_tools with every key's tools (McpRouter::tools()).
        $response = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Search', 'commands' => ['project_get', 'search_tools', 'execute_tools']])->assertCreated();

        $this->assertSame(['project_get', 'search_tools', 'execute_tools'], $response->json('data.commands'));
        $key = UserApiToken::query()->sole();
        $this->assertSame(['project_get', 'search_tools', 'execute_tools'], $key->permissions);

        $updated = $this->connectAi('PUT', "/api/mcp-tokens/{$key->id}/commands", ['commands' => ['project_get', 'execute_tools']])->assertOk();

        $this->assertSame(['project_get', 'execute_tools'], $updated->json('data.commands'));
        $this->assertSame(['project_get', 'execute_tools'], $key->refresh()->permissions);

        // Any other name is still refused.
        $refused = $this->connectAi('PUT', "/api/mcp-tokens/{$key->id}/commands", ['commands' => ['search_everything']])->assertStatus(422);
        $this->assertSame(['There is no such MCP tool: search_everything.'], $refused->json('errors.commands'));
        $this->assertSame(['project_get', 'execute_tools'], $key->refresh()->permissions);
    }

    public function test_a_token_without_a_lifetime_never_expires(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Forever'])->assertCreated();

        $this->assertNull($response->json('data.expires_at'));
        $this->assertNull($response->json('data.commands'));
        $this->assertNull(UserApiToken::query()->sole()->expires_at);
    }

    public function test_a_malformed_lifetime_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertInvalid422($this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Bad', 'expires_in' => 'soon']), 'expires_in');

        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_an_engine_without_a_tool_catalogue_still_limits_a_token_to_the_panels_tools(): void
    {
        $this->actingAs(User::factory()->create());
        // Engine 2.3.0: no tool catalogue and no tool limit on its own tokens; a key's limit is the panel's.
        $this->catalogue = null;
        $this->engineIgnoresMcpCommands = true;

        $response = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Some', 'commands' => ['project_get']])->assertCreated();

        $this->assertSame(['project_get'], $response->json('data.commands'));
        $this->assertSame(['project_get'], UserApiToken::query()->sole()->permissions);
    }

    public function test_a_token_may_be_minted_with_any_tool_a_key_reaches(): void
    {
        $this->owner();
        $this->catalogue[] = ['name' => 'wp_cli_run', 'toolset' => 'wordpress', 'access' => 'write', 'deletes' => true, 'project_scoped' => true];

        // The panel's own tool and an Engine tool the panel passes on.
        $response = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Some', 'commands' => ['project_delete', 'wp_cli_run']])->assertCreated();

        $this->assertSame(['project_delete', 'wp_cli_run'], $response->json('data.commands'));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_the_commands_of_a_token_are_replaced_with_any_tool_the_engine_offers(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get']);

        $response = $this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => ['mysql_database_list', 'project_delete']])->assertOk();

        $this->assertSame(['mysql_database_list', 'project_delete'], $response->json('data.commands'));
        $this->assertSame(11, $response->json('data.id'));
        $this->assertSame(['mysql_database_list', 'project_delete'], $this->mcpTokens[11]['commands']);
    }

    public function test_null_commands_is_every_tool(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get']);

        $this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => null])->assertOk();

        $this->assertNull($this->mcpTokens[11]['commands']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/mcp-tokens/11/commands')
            && $request->data() === ['commands' => null]);
    }

    public function test_a_tool_the_engine_does_not_offer_is_refused_without_a_token_change(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get']);

        $created = $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Outside', 'commands' => ['project_get', 'nope_tool']])->assertStatus(422);
        $updated = $this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => ['nope_tool']])->assertStatus(422);

        $this->assertSame(['There is no such MCP tool: nope_tool.'], $created->json('errors.commands'));
        $this->assertSame(['The server offers no such MCP tool: nope_tool.'], $updated->json('errors.commands'));
        $this->assertSame(['project_get'], $this->mcpTokens[11]['commands']);
        $this->assertSame(0, UserApiToken::query()->count());
        Http::assertNotSent(static fn (Request $request): bool => in_array($request->method(), ['POST', 'PUT'], true));
    }

    public function test_an_empty_or_missing_tool_list_is_refused_before_the_engine(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get']);

        $this->assertInvalid422($this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => []]), 'commands');
        $this->assertInvalid422($this->connectAi('PUT', '/api/mcp-tokens/11/commands', []), 'commands');

        $this->assertSame(['project_get'], $this->mcpTokens[11]['commands']);
        Http::assertNothingSent();
    }

    public function test_another_users_token_or_an_unknown_one_is_a_404_without_an_engine_call(): void
    {
        $this->ownedMcpToken(User::factory()->create(), 11, ['project_get']);
        $this->owner();
        $this->mcpTokens[12] = self::engineToken(12, 'operator');

        $this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => ['system_info']])->assertNotFound();
        $this->connectAi('PUT', '/api/mcp-tokens/12/commands', ['commands' => ['system_info']])->assertNotFound();
        $this->connectAi('PUT', '/api/mcp-tokens/99/commands', ['commands' => ['system_info']])->assertNotFound();

        $this->assertSame(['project_get'], $this->mcpTokens[11]['commands']);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_a_deleted_token_cannot_be_changed(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get'])->delete();

        $this->connectAi('PUT', '/api/mcp-tokens/11/commands', ['commands' => ['system_info']])->assertNotFound();

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_an_engine_token_made_before_keeps_its_projects_and_another_users_token_is_a_404(): void
    {
        $user = $this->owner();
        $this->ownedMcpToken($user, 11, ['project_get']);
        $this->ownedMcpToken(User::factory()->create(), 12);

        $refused = $this->connectAi('PUT', '/api/mcp-tokens/11/projects', ['projects' => null, 'engine_id' => EngineConnection::DEFAULT_ID])->assertStatus(422);
        $this->assertSame([McpTokenService::ENGINE_TOKEN_PROJECTS], $refused->json('errors.projects'));
        $this->connectAi('PUT', '/api/mcp-tokens/12/projects', ['projects' => null])->assertNotFound();
        $this->connectAi('PUT', '/api/mcp-tokens/99/projects', ['projects' => null])->assertNotFound();

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_a_user_may_hold_many_tokens(): void
    {
        $this->owner();

        foreach (['One', 'Two', 'Three'] as $name) {
            $this->connectAi('POST', '/api/mcp-tokens', ['name' => $name])->assertCreated();
        }

        $this->assertSame(['One', 'Two', 'Three'], array_column((array) $this->connectAi('GET', '/api/mcp-tokens')->json('data'), 'name'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertInvalid422(TestResponse $response, string $field): void
    {
        $response->assertStatus(422);
        $this->assertArrayHasKey($field, (array) $response->json('errors'));
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * Changing the tools or projects of a revoked key is refused by both
     * routes and changes nothing, as the Engine's 409 for its own revoked token.
     */
    public function test_a_revoked_key_cannot_be_changed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Gone', 'commands' => ['project_get']])->assertCreated();
        $key = UserApiToken::query()->sole();

        $this->connectAi('PUT', "/api/mcp-tokens/{$key->id}/revoke")->assertOk();
        $this->assertNotNull($key->refresh()->revoked_at);

        $this->connectAi('PUT', "/api/mcp-tokens/{$key->id}/commands", ['commands' => ['project_get', 'execute_tools']])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:486-491 (the refusal message)
            ->assertJsonPath('message', 'This token is revoked: it cannot be changed. Make a new one.');
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:163 (new: the same key on the API tab)
        $this->putJson("/api/user-api/tokens/{$key->id}/permissions", ['permissions' => null])->assertStatus(409);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: the project limit of a key is changed after it is made)
        $this->putJson("/api/user-api/tokens/{$key->id}/projects", ['projects' => null])->assertStatus(409);

        $key->refresh();
        $this->assertSame(['project_get'], $key->permissions);
        $this->assertNull($key->projects);

        // A key that is not revoked still changes.
        $this->connectAi('POST', '/api/mcp-tokens', ['name' => 'Live', 'commands' => ['project_get']])->assertCreated();
        $live = UserApiToken::query()->whereNull('revoked_at')->sole();
        $this->connectAi('PUT', "/api/mcp-tokens/{$live->id}/commands", ['commands' => ['project_get', 'execute_tools']])->assertOk();
        $this->assertSame(['project_get', 'execute_tools'], $live->refresh()->permissions);
    }
}
