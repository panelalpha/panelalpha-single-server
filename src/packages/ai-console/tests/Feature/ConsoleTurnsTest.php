<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Events\StartingStep;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use PanelAlpha\AiConsole\Agents\CompactionAgent;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Mcp\PanelMcpServer;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleToken;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Runs\StopSignal;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use Tests\Feature\ClientArea\EngineFixtures;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A console turn end to end on laravel/ai's own queued broadcasting: the
 * turn is a `BroadcastAgent` job (run here as the worker runs it, after a trip
 * through serialisation), the model is faked (laravel/ai's fake gateway) and
 * the panel's MCP server is stubbed (and real once). The agent works with
 * the user's own Connect AI MCP key and tools, laravel/ai stores the turn and broadcasts its
 * stream on the user's channel, the console settles it from the job's
 * callbacks, and a full context is compacted by the model first.
 */
final class ConsoleTurnsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Project list']);
    }

    public function test_a_turn_runs_with_the_users_mcp_tools_and_is_stored(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list'), $this->mcpTool('project_delete', destructive: true)]);
        ConsoleAgent::fake(['You have no projects yet.']);
        $state = app(Conversations::class)->create($user);

        $invocationId = app(Conversations::class)->send($user, $state, 'List my projects');
        $payload = $this->runQueuedTurn();

        // Only the conversation went to the queue: no MCP call, no key.
        $this->assertDoesNotMatchRegularExpression('/\d+\|[A-Za-z0-9]{48}/', $payload);

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
        $this->assertNull($state->invocation_id);

        // The console minted the user's own Connect AI key in the worker and called the panel's MCP server with it.
        $token = ConsoleToken::query()->where('user_id', $user->id)->firstOrFail();
        $key = UserApiToken::query()->whereKey($token->user_api_token_id)->firstOrFail();
        $this->assertSame([$user->id, UserApiKind::MCP, 'AI Console'], [$key->user_id, $key->kind, $key->name]);
        $this->assertStringStartsWith($key->id.'|', $token->token);
        $this->assertStringNotContainsString($token->token, (string) DB::table('ai_console_tokens')->value('token'));
        $this->assertSame('Bearer '.$token->token, $this->mcpCalls[0]['authorization'] ?? null);
        $this->assertContains('tools/list', array_column($this->mcpCalls, 'method'));

        ConsoleAgent::assertQueued('List my projects');
        ConsoleAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $names = array_map(static fn ($tool): string => method_exists($tool, 'name') ? $tool->name() : '', [...$prompt->agent->tools()]);

            return $prompt->prompt === 'List my projects'
                && in_array('mcp_tools_project_list', $names, true)
                && in_array('mcp_tools_project_delete', $names, true)
                && str_contains((string) $prompt->agent->instructions(), 'Manages your hosting projects.');
        });

        // laravel/ai stored the turn.
        $roles = DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->orderBy('id')->pluck('role')->all();
        $this->assertSame(['user', 'assistant'], $roles);
        $this->assertSame('You have no projects yet.', DB::table('agent_conversation_messages')->where('role', 'assistant')->value('content'));
        $this->assertSame('Project list', DB::table('agent_conversations')->where('id', $state->id)->value('title'));

        // laravel/ai broadcast the stream under each event's own name; the console its turn events.
        $stream = $this->streamEventNames($invocationId);
        $this->assertContains('stream_start', $stream);
        $this->assertContains('text_delta', $stream);
        $this->assertContains('stream_end', $stream);
        $console = array_column($this->consoleEvents($state->id), 'type');
        $this->assertSame(['turn_queued', 'turn_started'], array_slice($console, 0, 2));
        $this->assertContains('conversation_updated', $console);
        $this->assertSame('completed', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
        foreach ($this->broadcasts as $broadcast) {
            $this->assertSame(['private-'.$user->receivesBroadcastNotificationsOn()], $broadcast['channels']);
        }
    }

    public function test_the_console_works_with_the_panels_own_mcp_tools_with_the_api_switched_off_and_a_revoked_key_is_minted_again(): void
    {
        $user = User::factory()->create();
        // The API switch and the IP firewall refuse every outside client: they do not govern the console.
        $this->app->instance(UserApiGate::class, new class implements UserApiGate
        {
            public function refusal(string $kind, ?string $ip, mixed $keyIps): ?string
            {
                return 'MCP is turned off.';
            }
        });
        ConsoleAgent::fake(['You have no projects yet.', 'Still none.']);
        $state = app(Conversations::class)->create($user);

        $listed = function (AgentPrompt $prompt): bool {
            $names = array_map(static fn ($tool): string => method_exists($tool, 'name') ? $tool->name() : '', [...$prompt->agent->tools()]);

            return in_array('mcp_tools_project_list', $names, true)
                && in_array('mcp_tools_search_tools', $names, true)
                && in_array('mcp_tools_execute_tools', $names, true)
                && in_array('task_wait', $names, true)
                && str_contains((string) $prompt->agent->instructions(), trim(explode("\n", McpRouter::INSTRUCTIONS)[0]));
        };
        app(Conversations::class)->send($user, $state, 'List my projects');
        $this->runQueuedTurn();
        ConsoleAgent::assertPrompted($listed);
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->refresh()->status);
        $first = ConsoleToken::query()->where('user_id', $user->id)->firstOrFail()->user_api_token_id;

        // The user revokes the key in Connect AI: the next turn mints a fresh one.
        UserApiToken::query()->whereKey($first)->update(['revoked_at' => now()]);
        app(Conversations::class)->send($user, $state->refresh(), 'And now?');
        $this->runQueuedTurn();

        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->refresh()->status);
        $second = ConsoleToken::query()->where('user_id', $user->id)->firstOrFail()->user_api_token_id;
        $this->assertNotSame($first, $second);
        $this->assertTrue(UserApiToken::query()->whereKey($second)->firstOrFail()->isUsable());
    }

    public function test_a_replaced_turn_is_not_settled_by_the_old_one(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        ConsoleAgent::fake(['an old answer']);
        $state = app(Conversations::class)->create($user);
        app(Conversations::class)->send($user, $state, 'hello');
        $newer = (string) Str::uuid7();
        $state->forceFill(['status' => ConsoleConversation::STATUS_QUEUED, 'invocation_id' => $newer])->save();

        $this->runQueuedTurn();

        $this->assertSame($newer, $state->refresh()->invocation_id);
        $this->assertSame(ConsoleConversation::STATUS_QUEUED, $state->status);
        $this->assertSame([], $this->consoleEvents($state->id, 'turn_finished'));
    }

    public function test_stop_ends_the_run_before_its_next_step(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        ConsoleAgent::fake(['never sent']);
        $state = app(Conversations::class)->create($user);
        $invocationId = app(Conversations::class)->send($user, $state, 'please stop');
        StopSignal::request($invocationId);

        $this->runQueuedTurn();

        // laravel/ai's Stop middleware ended the run before the model was asked.
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->refresh()->status);
        $this->assertSame('stopped', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
        $this->assertFalse(StopSignal::requested($invocationId));
    }

    public function test_a_failing_mcp_server_fails_the_turn_and_keeps_the_users_message(): void
    {
        $user = User::factory()->create();
        ConsoleAgent::fake(['never']);
        $this->app->instance(PanelMcpServer::class, new class extends PanelMcpServer
        {
            public function __construct() {}

            public function handle(Request $request): Response
            {
                return new JsonResponse(['message' => 'Server Error'], 500);
            }
        });
        $state = app(Conversations::class)->create($user);
        $invocationId = app(Conversations::class)->send($user, $state, 'hi');

        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_FAILED, $state->status);
        $this->assertNotNull($state->last_error);
        $this->assertContains('stream_failed', $this->streamEventNames($invocationId));
        $this->assertSame('failed', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
        $this->assertSame('hi', DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->value('content'));
        $this->assertSame(ConsoleTurns::UNTITLED, DB::table('agent_conversations')->where('id', $state->id)->value('title'));

        // Retry, the server back: the prompt is stored once and the conversation is named after the answered turn.
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        ConsoleAgent::fake(['Hello!']);
        app(Conversations::class)->retry($user, $state->refresh());
        $this->runQueuedTurn();

        $this->assertSame(['user', 'assistant'], DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->orderBy('id')->pluck('role')->all());
        $this->assertSame('Project list', DB::table('agent_conversations')->where('id', $state->id)->value('title'));
    }

    public function test_a_full_context_is_compacted_by_the_model_before_the_turn(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        CompactionAgent::fake(['User goals: deploy the shop.']);
        ConsoleAgent::fake(['Continuing from the summary.']);
        $state = app(Conversations::class)->create($user);
        $store = app(ConsoleConversationStore::class);
        foreach (['first question', 'second question', 'third question'] as $question) {
            $store->storeUserMessage($state->id, $user->getMorphClass(), $user->id, ConsoleAgent::class, new UserMessage($question));
            $this->storeAnswer($state->id, $user, 'answer to '.$question);
        }
        $state->forceFill(['context_tokens' => ConversationCompactor::limit() + 1])->save();

        $sent = [];
        Event::listen(StartingStep::class, function (StartingStep $step) use (&$sent): void {
            if ($step->agent instanceof ConsoleAgent) {
                $sent[] = array_map(static fn ($message): string => (string) $message->content, $step->messages);
            }
        });

        app(Conversations::class)->send($user, $state, 'And now?');
        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame('User goals: deploy the shop.', $state->summary);
        $this->assertSame(1, $state->compactions);
        $history = $state->compactionHistory();
        $this->assertCount(1, $history);
        $this->assertSame(1, $history[0]->id);
        $this->assertSame(Compaction::TRIGGER_AUTO, $history[0]->trigger);
        $this->assertSame(2, $history[0]->messagesCompacted);
        $this->assertSame('User goals: deploy the shop.', $history[0]->summary);
        CompactionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'USER: first question')
            && ! str_contains($prompt->prompt, 'second question'));

        // The model was sent only the turns after the summary (laravel/ai's StartingStep sees the step as sent).
        $this->assertNotSame([], $sent);
        $this->assertNotContains('first question', $sent[0]);
        $this->assertContains('second question', $sent[0]);
        $this->assertSame('And now?', $sent[0][count($sent[0]) - 1]);
        ConsoleAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains((string) $prompt->agent->instructions(), '<conversation_summary>'));
        $types = array_column($this->consoleEvents($state->id), 'type');
        $this->assertContains('compaction_started', $types);
        $this->assertContains('compaction_finished', $types);
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
    }

    /**
     * Run the newest queued `BroadcastAgent` the way the worker does: after a
     * trip through serialisation, `failed()` on an exception.
     *
     * @return string the serialised job
     */
    private function runQueuedTurn(): string
    {
        $job = Queue::pushed(ConsoleTurnJob::class)->last();
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        $payload = serialize($job);
        // No closure in the job: the encoded paid image cannot rebuild one from its source (#389).
        $this->assertStringNotContainsString('SerializableClosure', $payload);
        $job = unserialize($payload);
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }

        return $payload;
    }

    private function storeAnswer(string $conversationId, User $user, string $text): void
    {
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversationId,
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
            'agent' => ConsoleAgent::class,
            'role' => 'assistant',
            'content' => $text,
            'attachments' => '[]',
            'steps' => (string) json_encode([['content' => $text, 'tool_calls' => [], 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => []]]),
            'usage' => '[]',
            'meta' => '[]',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
