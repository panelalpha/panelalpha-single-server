<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * What `<panel>/mcp` answers a body that is not one JSON-RPC request: a list
 * is a batch, which is not supported; anything else that is not an object,
 * and an object that is neither a request nor a response, is an invalid
 * request that says what is wrong. `{}` decodes to an empty PHP array, which
 * is no batch.
 */
final class McpRequestShapeTest extends TestCase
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
    }

    private function send(string $body): TestResponse
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), null, null)['plain_text_token'];

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        return $this->call('POST', '/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$key,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_an_empty_object_is_an_invalid_request_not_a_batch(): void
    {
        $this->send('{}')
            ->assertStatus(400)
            // CA reads: src/frontend/client-area/src/views/account/settings/api/ApiActivityCell.vue:41 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('error.code', -32600)
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('error.message', 'Invalid Request: name the method.')
            // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('id', null);

        // A message with an id and no method names its id.
        $this->send('{"jsonrpc":"2.0","id":7}')
            ->assertStatus(400)
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('error.message', 'Invalid Request: name the method.')
            // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('id', 7);
    }

    public function test_a_body_that_is_not_an_object_says_so(): void
    {
        foreach (['"tools/list"', '1', 'true', 'null'] as $body) {
            $this->send($body)
                ->assertStatus(400)
                // CA reads: src/frontend/client-area/src/views/account/settings/api/ApiActivityCell.vue:41 (new: the AI client reads the JSON-RPC answer)
                ->assertJsonPath('error.code', -32600)
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the AI client reads the JSON-RPC answer)
                ->assertJsonPath('error.message', 'Invalid Request: send a JSON-RPC message object.');
        }
    }

    public function test_a_list_is_still_a_batch(): void
    {
        foreach (['[]', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]'] as $body) {
            $this->send($body)
                ->assertStatus(400)
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the AI client reads the JSON-RPC answer)
                ->assertJsonPath('error.message', 'Invalid Request: send one JSON-RPC message per request; batches are not supported.');
        }
    }

    public function test_a_notification_and_a_response_are_still_accepted_without_an_answer(): void
    {
        $this->send('{"jsonrpc":"2.0","method":"notifications/initialized"}')->assertStatus(202);
        $this->send('{"jsonrpc":"2.0","id":1,"result":{}}')->assertStatus(202);
    }

    public function test_a_request_is_answered(): void
    {
        $this->send('{"jsonrpc":"2.0","id":1,"method":"ping"}')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27 (new: the AI client reads the JSON-RPC answer)
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result', []);
    }
}
