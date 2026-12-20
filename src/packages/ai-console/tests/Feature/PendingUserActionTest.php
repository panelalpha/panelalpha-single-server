<?php

namespace Tests\AiConsole\Feature;

use App\Auth\PendingUserActions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Mcp\ConsoleTokens;
use PanelAlpha\AiConsole\Mcp\PanelMcpServer;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleToken;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Tools\ServicesList;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The AI Console holds a user who must first change their password or set up
 * the admin-forced 2FA, as every Client Area route does (`user-action`,
 * the host's `PendingUserActions`):
 *
 * - every `/api/ai-console/*` route answers 403 with what they must do: no
 *   conversation, turn, setting or preference is reached;
 * - the console's in-process MCP calls (the user's own console key, marked
 *   `McpRouter::IN_PANEL`) are refused by the panel's MCP server as an
 *   outside client's are, before any tool runs;
 * - a turn queued before the hold fails with that message before it reaches
 *   the panel's MCP server or mints a key; a turn the hold catches half-way
 *   says it too, and the console's own tools answer it to the model.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class PendingUserActionTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Never named']);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function holds(): array
    {
        return [
            'password change' => [PendingUserActions::CHANGE_PASSWORD, ['password_change_required' => true]],
            'forced 2FA past its deadline' => [PendingUserActions::ENABLE_TWO_FACTOR, ['two_factor_required_at' => '-1 minute']],
        ];
    }

    /**
     * @param  array<string, mixed>  $hold
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('holds')]
    public function test_every_console_route_is_refused_while_the_user_is_held(string $message, array $hold): void
    {
        $user = $this->held($hold);
        $state = app(Conversations::class)->create($user);
        $conversation = '/api/ai-console/conversations/'.$state->id;

        $calls = [
            ['GET', '/api/ai-console', []],
            ['PUT', '/api/ai-console/settings', ['driver' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'api_key' => 'sk-ant-other']],
            ['PUT', '/api/ai-console/preferences', ['auto_approve' => true]],
            ['PUT', '/api/ai-console/skills', ['enabled' => false]],
            ['GET', '/api/ai-console/models', []],
            ['GET', '/api/ai-console/conversations', []],
            ['POST', '/api/ai-console/conversations', ['message' => 'List my projects']],
            ['GET', $conversation, []],
            ['POST', $conversation.'/messages', ['message' => 'And now?']],
            ['POST', $conversation.'/retry', []],
            ['POST', $conversation.'/compact', []],
            ['DELETE', $conversation, []],
        ];
        foreach ($calls as [$method, $path, $body]) {
            // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:223 (new: the AI Console page)
            $this->actingAs($user)->json($method, $path, $body)
                ->assertForbidden()
                // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:210 (the error message)
                ->assertJsonPath('message', $message);
        }

        // Nothing was queued, minted, changed or deleted.
        Queue::assertNotPushed(ConsoleTurnJob::class);
        $this->assertSame(0, ConsoleToken::query()->count());
        $this->assertNotNull(ConsoleConversation::query()->find($state->id));
        $this->assertSame('test-model', config('ai-console.provider.model'));
    }

    /**
     * @param  array<string, mixed>  $hold
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('holds')]
    public function test_the_consoles_in_process_mcp_calls_hit_the_same_gate(string $message, array $hold): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        // The console's own key, minted before the hold.
        $key = app(ConsoleTokens::class)->for($user)->token;
        $this->assertSame(200, $this->inPanel($key, 'tools/list')->getStatusCode());

        $user->forceFill(self::state($hold))->save();

        foreach (['tools/list' => [], 'tools/call' => ['name' => 'project_list', 'arguments' => new \stdClass]] as $method => $params) {
            $refused = $this->inPanel($key, $method, $params);
            $this->assertSame(403, $refused->getStatusCode());
            $this->assertSame($message, json_decode((string) $refused->getContent(), true)['error']['message'] ?? null);
        }
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $hold
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('holds')]
    public function test_a_turn_queued_before_the_hold_fails_with_what_the_user_must_do(string $message, array $hold): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        ConsoleAgent::fake(['never sent']);
        $state = app(Conversations::class)->create($user);
        $invocationId = app(Conversations::class)->send($user, $state, 'List my projects');

        $user->forceFill(self::state($hold))->save();
        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_FAILED, $state->status);
        $this->assertSame($message, $state->last_error);
        $finished = $this->consoleEvents($state->id, 'turn_finished')[0] ?? [];
        $this->assertSame([$invocationId, 'failed', $message], [$finished['invocation_id'] ?? null, $finished['status'] ?? null, $finished['error'] ?? null]);
        // The panel's MCP server was never called and no key was minted.
        $this->assertSame([], $this->mcpCalls);
        $this->assertSame(0, ConsoleToken::query()->count());
    }

    public function test_a_turn_the_hold_catches_half_way_says_what_the_user_must_do(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $invocationId = app(Conversations::class)->send($user, $state, 'List my projects');
        $state->refresh();

        // The panel's MCP server refused the console's key mid-turn: the user was held meanwhile.
        $user->forceFill(['password_change_required' => true])->save();
        app(ConsoleTurns::class)->failed($state->id, $user->id, $invocationId, 'List my projects', [], new AuthorizationRequiredException('refused'));

        $this->assertSame(PendingUserActions::CHANGE_PASSWORD, $state->refresh()->last_error);
    }

    public function test_the_consoles_own_tools_answer_the_hold_to_the_model(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/SystemController.php:52 -> info(), {data:{…, sites_base_domain}}
            'engine.example.com/api/system/info' => Http::response(['data' => ['sites_base_domain' => 'sites.example.net']]),
        ]);
        $user = User::factory()->create();
        $this->assertArrayHasKey('services', $this->answer(new ServicesList($user)));

        $user->forceFill(['password_change_required' => true])->save();

        $this->assertSame(['error' => PendingUserActions::CHANGE_PASSWORD], $this->answer(new ServicesList($user->fresh())));
    }

    /**
     * @param  array<string, mixed>  $hold
     */
    private function held(array $hold): User
    {
        $user = User::factory()->create();
        $user->forceFill(self::state($hold))->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $hold
     * @return array<string, mixed>
     */
    private static function state(array $hold): array
    {
        return array_map(static fn (mixed $value): mixed => is_string($value) ? Carbon::now()->modify($value) : $value, $hold);
    }

    /**
     * One JSON-RPC message to the panel's MCP server as the console sends it
     * (`PanelMcpTransport`): in this process, with the console's key.
     *
     * @param  array<string, mixed>  $params
     */
    private function inPanel(string $key, string $method, array $params = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create(url('/mcp'), 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$key,
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass : $params]));

        return app(PanelMcpServer::class)->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(ServicesList $tool): array
    {
        return (array) json_decode($tool->handle(new ToolRequest([])), true);
    }

    private function runQueuedTurn(): void
    {
        $job = Queue::pushed(ConsoleTurnJob::class)->last();
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        $job = unserialize(serialize($job));
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }
    }
}
