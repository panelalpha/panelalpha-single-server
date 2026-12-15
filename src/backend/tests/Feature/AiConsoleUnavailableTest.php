<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * This release does not offer the AI Console (package `panelalpha/ai-console`,
 * `ai-console.available`, off unless `AI_CONSOLE_AVAILABLE=true`): `/home` says
 * off and its API answers 404 in every edition, even on a panel that stored its
 * switch on before. Connect AI's `/mcp` is not part of it and still answers.
 */
final class AiConsoleUnavailableTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string CONVERSATION = '0b6f5f0e-6a43-4a43-9f3c-2b1d8a6b9c11';

    public function test_the_release_does_not_offer_the_console(): void
    {
        $this->assertNotTrue(config('ai-console.available'));
    }

    public function test_home_says_off_even_with_the_switch_stored_on(): void
    {
        Setting::set('ai-console-enabled', 'true');
        config(['ai-console.enabled' => true]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', false);
    }

    /** @return array<string, array{string, string}> */
    public static function consoleRoutes(): array
    {
        $conversation = '/api/ai-console/conversations/'.self::CONVERSATION;

        return [
            'console' => ['GET', '/api/ai-console'],
            'settings' => ['PUT', '/api/ai-console/settings'],
            'models' => ['POST', '/api/ai-console/models'],
            'panelalpha usage' => ['GET', '/api/ai-console/panelalpha/usage'],
            'preferences' => ['PUT', '/api/ai-console/preferences'],
            'skills' => ['PUT', '/api/ai-console/skills'],
            'skills sync' => ['POST', '/api/ai-console/skills/sync'],
            'conversations' => ['GET', '/api/ai-console/conversations'],
            'new conversation' => ['POST', '/api/ai-console/conversations'],
            'conversation' => ['GET', $conversation],
            'message' => ['POST', $conversation.'/messages'],
            'approvals' => ['POST', $conversation.'/approvals'],
            'files' => ['GET', $conversation.'/files'],
        ];
    }

    #[DataProvider('consoleRoutes')]
    public function test_its_routes_refuse(string $method, string $uri): void
    {
        Setting::set('ai-console-enabled', 'true');
        $body = ['message' => 'List my projects', 'driver' => 'anthropic', 'model' => 'claude-haiku-5', 'enabled' => true];

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:223 (new: the AI Console's requests)
        $this->actingAs(User::factory()->create())->json($method, $uri, $body)->assertNotFound();

        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:223 (new: the AI Console's requests)
        $this->json($method, $uri, $body)->assertUnauthorized();
    }

    public function test_connect_ai_mcp_still_answers(): void
    {
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        Setting::set('ai-console-enabled', 'true');
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/McpTokenController.php:161 -> check()
        // Engine: core/app/Mcp/Servers/EngineServer.php:61 -> class EngineServer extends Server
        Http::fake([
            'engine.example.com/mcp/check' => Http::response(['valid' => true]),
            'engine.example.com/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]),
        ]);
        $this->ownedMcpBearer(6, secret: 'client-engine-token');

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Authorization' => 'Bearer 6|client-engine-token',
            'Accept' => 'application/json, text/event-stream',
        ]);

        $response->assertOk();
        $this->assertStringContainsString('"jsonrpc"', (string) $response->streamedContent());
    }
}
