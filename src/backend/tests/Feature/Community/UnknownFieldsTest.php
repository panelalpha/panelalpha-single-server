<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A field the request does not take is refused (422, naming it), where
 * leaving a field out means "no limit": a token's limits, the API switches,
 * a change made by a tool. Dropped silently, `commands` sent for `permissions`
 * would give a token for every operation.
 */
final class UnknownFieldsTest extends TestCase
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
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_a_token_with_a_misspelled_limit_is_refused_not_made_unlimited(): void
    {
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $refused = $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'x', 'commands' => ['project_list']])->assertUnprocessable();
        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the error names the field and the ones the request takes)
        $this->assertSame(['`commands` is not a field of this request; it takes: kind, name, expires_in, permissions, projects.'], $refused->json('errors.commands'));
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI', 'permision' => ['GET /labels'], 'project' => ['site1']])
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: every unknown field is named)
            ->assertUnprocessable()->assertJsonValidationErrors(['permision', 'project']);
        $this->assertSame(0, UserApiToken::query()->count());

        // The fields the Client Area sends, as before.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $made = $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'x', 'permissions' => ['project_list'], 'expires_in' => null])->assertCreated();
        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the token keeps its limit)
        $this->assertSame(['project_list'], $made->json('data.permissions'));

        // A change of the limit with a misspelled extra field changes nothing.
        $id = (int) $made->json('data.id');
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:163 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->putJson('/api/user-api/tokens/'.$id.'/permissions', ['permissions' => null, 'projets' => ['site1']])
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the unknown field is named)
            ->assertUnprocessable()->assertJsonValidationErrors(['projets']);
        $this->assertSame(['project_list'], UserApiToken::query()->findOrFail($id)->permissions);
    }

    public function test_a_connect_ai_token_with_a_misspelled_limit_is_refused(): void
    {
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $this->actingAs($this->owner)->postJson('/api/mcp-tokens', ['name' => 'Codex', 'command' => ['project_list']])
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38
            ->assertUnprocessable()->assertJsonValidationErrors(['command']);
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_a_misspelled_switch_is_refused_and_the_switches_stay(): void
    {
        $this->actingAs($this->owner);

        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enable' => false])
            ->assertUnprocessable()->assertJsonValidationErrors(['rest_enable']);
        $this->assertTrue(app(ApiAccessSwitches::class)->restEnabled());

        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => false])->assertOk();
        $this->assertFalse(app(ApiAccessSwitches::class)->restEnabled());
    }

    public function test_a_change_with_a_misspelled_argument_is_refused_over_mcp_and_rest(): void
    {
        // `src` for `source`: the rule would have opened port 22 to every address.
        $arguments = ['action' => 'allow', 'port' => '22', 'src' => TestNetwork::public(7), 'confirm' => true];

        $result = $this->toolCall($this->key(), 'firewall_rule_create', $arguments);

        $this->assertTrue($result['isError']);
        $this->assertStringStartsWith('`src` is not an argument of firewall_rule_create; it takes: ', $this->text($result));

        $rest = $this->postJson('/api/server/firewall/rules', $arguments, ['Authorization' => 'Bearer '.$this->restKey()]);
        $rest->assertUnprocessable();
        $this->assertStringStartsWith('`src` is not an argument of firewall_rule_create', (string) $rest->json('message'));

        Http::assertNothingSent();
    }

    public function test_a_read_with_an_extra_argument_still_runs(): void
    {
        $this->engineAnswers['GET /api/firewall/status'] = [['data' => ['provider' => 'ufw', 'enabled' => true]], 200];

        $result = $this->toolCall($this->key(), 'firewall_status', ['verbose' => true]);

        $this->assertFalse($result['isError'], $this->text($result));
    }

    private function restKey(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::REST, 'CI', null, null)['plain_text_token'];
    }

    private function key(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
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

        return (array) (json_decode(self::body($response), true)['result'] ?? []);
    }

    private static function body(TestResponse $response): string
    {
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (string) end($lines);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
