<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Connect AI token routes work per user; the bodies keep the Engine's
 * token objects' shape, `projects` included.
 *
 * - `POST /api/mcp-tokens` makes an MCP key of the user, with no Engine call.
 * - `GET /api/mcp-tokens` lists the user's keys and reads the Engine list once
 *   for the Engine tokens made before, keeping the user's; a row whose Engine
 *   token is gone is deleted.
 * - `PUT /api/mcp-tokens/{id}/revoke` and `DELETE /api/mcp-tokens/{id}` answer
 *   404 for a token the user does not own, with no Engine call; `DELETE` also
 *   drops the row.
 *
 * CA: `apis/Api.js:120-124` (`Api.mcp.*`); the list reads `response.data.data`
 * (`McpTokensSection.vue:231`), create reads `response.data.data.plain_text_token`
 * (`McpTokenCreateModal.vue:144`), revoke reads `revoked_at`
 * (`McpTokensSection.vue:98`).
 *
 * Engine: `core/routes/api.php:81-85`; token objects from
 * `core/app/Http/Controllers/McpTokenController.php:178-188` (`formatToken`:
 * id, name, projects, last_used_at, revoked_at, created_at), the create answer
 * adds `plain_text_token` (`:97-102`), delete answers `{data:{id}}` (`:153`).
 */
final class McpTokenOwnershipTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @param  list<string>  $projects
     * @return array<string, mixed>
     */
    private function engineToken(int $id, string $name = 'Claude', array $projects = []): array
    {
        return [
            'id' => $id, 'name' => $name, 'projects' => $projects, 'last_used_at' => null,
            'revoked_at' => null, 'created_at' => '2026-10-13T00:00:00+00:00',
        ];
    }

    private function own(User $user, int $engineTokenId): McpToken
    {
        return McpToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => 'Claude',
        ]);
    }

    public function test_a_new_token_is_a_key_of_its_user_made_without_the_engine(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $logged = $this->captureLogs();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $response = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex']);

        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:31
        $response->assertStatus(201)->assertJsonPath('data.projects', null);
        $plain = (string) $response->json('data.plain_text_token');
        $this->assertSame(
            [['user_id' => $user->id, 'kind' => UserApiKind::MCP, 'name' => 'Codex']],
            UserApiToken::query()->get()->map(static fn (UserApiToken $key): array => ['user_id' => $key->user_id, 'kind' => $key->kind, 'name' => $key->name])->all(),
        );
        $this->assertSame(0, McpToken::query()->count());
        Http::assertNothingSent();
        // The plain-text token is handed over once and never logged.
        $this->assertStringNotContainsString($plain, implode("\n", $logged->messages));
    }

    public function test_the_list_shows_only_the_users_tokens_from_one_engine_read(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->own($alice, 5);
        $this->own($bob, 6);
        // Alice's row whose Engine token was deleted elsewhere.
        $this->own($alice, 9);
        // Engine: core/app/Http/Controllers/McpTokenController.php:35 -> index(), newest first
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => [
            $this->engineToken(7, 'Operator'),
            $this->engineToken(6),
            $this->engineToken(5),
        ]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $response = $this->actingAs($alice)->getJson('/api/mcp-tokens');

        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:28
        // The Engine's token object, with the Engine it is on.
        $response->assertOk()->assertExactJson(['data' => [[...$this->engineToken(5), 'engine_id' => 1]]]);
        $this->assertCount(1, Http::recorded());
        // The stale row goes; another user's row and an unowned Engine token are untouched.
        $this->assertSame([5, 6], McpToken::query()->orderBy('engine_token_id')->pluck('engine_token_id')->all());
    }

    public function test_a_token_the_user_does_not_own_is_404_without_an_engine_call(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->own(User::factory()->create(), 6);
        Http::fake();

        // 6 is another user's token, 7 is the Engine operator's own (no row).
        foreach ([6, 7] as $id) {
            // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
            $this->actingAs($alice)->putJson("/api/mcp-tokens/{$id}/revoke")->assertNotFound();
            // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
            $this->actingAs($alice)->deleteJson("/api/mcp-tokens/{$id}")->assertNotFound();
        }

        Http::assertNothingSent();
        $this->assertTrue(McpToken::query()->where('engine_token_id', 6)->exists());
        // A refused mutation logs no activity.
        $this->assertDatabaseMissing('activity_logs', ['user_id' => $alice->id]);
    }

    public function test_deleting_an_owned_token_drops_its_row(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->own($alice, 5);
        // Engine: core/app/Http/Controllers/McpTokenController.php:148 -> destroy(), {data:{id}}
        Http::fake(['engine.example.com/api/mcp-tokens/5' => Http::response(['data' => ['id' => 5]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($alice)->deleteJson('/api/mcp-tokens/5')->assertOk();

        $this->assertSame(0, McpToken::query()->count());
    }

    public function test_two_users_never_see_revoke_or_delete_each_others_tokens(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $aliceKey = $this->actingAs($alice)->postJson('/api/mcp-tokens', ['name' => 'Alice AI'])->assertStatus(201)->json('data.id');
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $bobKey = $this->actingAs($bob)->postJson('/api/mcp-tokens', ['name' => 'Bob AI'])->assertStatus(201)->json('data.id');

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $aliceList = $this->actingAs($alice)->getJson('/api/mcp-tokens');
        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27
        $aliceList->assertOk()->assertJsonPath('data.*.id', [$aliceKey]);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:57
        $bobList = $this->actingAs($bob)->getJson('/api/mcp-tokens');
        // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27
        $bobList->assertOk()->assertJsonPath('data.*.id', [$bobKey]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
        $this->actingAs($alice)->putJson("/api/mcp-tokens/{$bobKey}/revoke")->assertNotFound();
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($alice)->deleteJson("/api/mcp-tokens/{$bobKey}")->assertNotFound();
        Http::assertNothingSent();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
        $revoked = $this->actingAs($bob)->putJson("/api/mcp-tokens/{$bobKey}/revoke");
        // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:100
        $revoked->assertOk();
        $this->assertNotNull($revoked->json('data.revoked_at'));
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($bob)->deleteJson("/api/mcp-tokens/{$bobKey}")->assertOk();
        $this->assertSame([$aliceKey], UserApiToken::query()->pluck('id')->all());
    }

    public function test_an_engine_token_and_a_key_with_the_same_id_are_told_apart_by_the_engine(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $key = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertStatus(201)->json('data.id');
        $this->own($user, $key);
        // Engine: core/app/Http/Controllers/McpTokenController.php:148 -> destroy(), {data:{id}}
        Http::fake(["engine.example.com/api/mcp-tokens/{$key}" => Http::response(['data' => ['id' => $key]])]);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106 (the list names an Engine token's Engine, and the CA passes it on)
        $this->actingAs($user)->deleteJson("/api/mcp-tokens/{$key}?engine_id=1")->assertOk();
        $this->assertSame(0, McpToken::query()->count());
        $this->assertSame([$key], UserApiToken::query()->pluck('id')->all());

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:106
        $this->actingAs($user)->deleteJson("/api/mcp-tokens/{$key}")->assertOk();
        $this->assertSame(0, UserApiToken::query()->count());
    }

    /**
     * Every log line written from here on, with its context (an exception's
     * text and trace included).
     */
    private function captureLogs(): object
    {
        $logged = new class
        {
            /** @var list<string> */
            public array $messages = [];
        };
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($logged): void {
            $context = [];
            foreach ($event->context as $key => $value) {
                $context[] = $key.'='.($value instanceof \Throwable ? (string) $value : json_encode($value));
            }
            $logged->messages[] = $event->message.' '.implode(' ', $context);
        });

        return $logged;
    }

    /**
     * The form request path ({@see \PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields}):
     * `commands` over its `max:2000` is one refusal on the list, before
     * `commands.*` (`distinct`) compares every item with every other one.
     */
    public function test_a_command_list_over_its_cap_is_one_refusal_and_makes_no_key(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $response = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex', 'commands' => array_fill(0, 2001, 'project_list')]);

        // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38
        $response->assertStatus(422)->assertJsonPath('errors.commands.0', 'The commands field must not have more than 2000 items.');
        $this->assertSame(['commands'], array_keys((array) $response->json('errors')));
        $this->assertSame(0, UserApiToken::query()->count());
    }
}
