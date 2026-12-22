<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Models\UserApiToken;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A call to `<panel>/mcp` refused for the user's own MCP key, because the key
 * is revoked or the `mcp` rate limit is reached, is in the key's API activity,
 * as the REST gate logs the same refusals; a bearer that is no key of the
 * user's is not logged.
 */
final class McpRefusedKeyActivityTest extends TestCase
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
    }

    public function test_a_call_with_a_revoked_key_is_logged_for_the_key(): void
    {
        $plain = $this->mcpKey();
        $key = UserApiToken::query()->latest('id')->firstOrFail();
        $key->forceFill(['revoked_at' => now()])->save();

        $this->mcp($plain, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'project_list', 'arguments' => []]])
            ->assertUnauthorized();
        $this->mcp('999|not-a-key', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'project_list', 'arguments' => []]])
            ->assertUnauthorized();

        $rows = ApiActivityLog::query()->get();
        $this->assertCount(1, $rows);
        $row = $rows->firstOrFail();
        $this->assertSame([ApiActivityLog::KIND_MCP, ApiActivityLog::TOKEN_USER, $key->id, $this->owner->id], [$row->kind, $row->token_type, $row->token_id, $row->user_id]);
        $this->assertSame(['project_list', 'error', ApiKeyGate::REVOKED], [$row->action, $row->status, $row->error_message]);
    }

    public function test_a_call_the_rate_limit_refuses_is_logged_for_the_key(): void
    {
        $plain = $this->mcpKey();
        $key = UserApiToken::query()->latest('id')->firstOrFail();

        $refused = null;
        for ($i = 1; $i <= 61 && $refused === null; $i++) {
            $response = $this->mcp($plain, ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'ping']);
            if ($response->status() === 429) {
                $refused = $response;
            }
        }

        $this->assertNotNull($refused, 'The mcp rate limit never refused a call.');
        $rows = ApiActivityLog::query()->get();
        $this->assertCount(1, $rows);
        $row = $rows->firstOrFail();
        $this->assertSame([ApiActivityLog::KIND_MCP, ApiActivityLog::TOKEN_USER, $key->id], [$row->kind, $row->token_type, $row->token_id]);
        $this->assertSame(['ping', 'error'], [$row->action, $row->status]);
        $this->assertSame($refused->json('error.message'), $row->error_message);
    }

    /** A new MCP key of the owner; its plain text. */
    private function mcpKey(): string
    {
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $created = $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the API tab shows the key once)
        return (string) $created->json('data.plain_text_token');
    }

    /**
     * An MCP client's call to `<panel>/mcp` with a bearer.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function mcp(string $bearer, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        return $this->postJson('/mcp', $body, ['Authorization' => 'Bearer '.$bearer, 'Accept' => 'application/json, text/event-stream']);
    }
}
