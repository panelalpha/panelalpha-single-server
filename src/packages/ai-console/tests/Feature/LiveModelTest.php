<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Illuminate\Support\Str;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The console against a real model, with the Engine's MCP server stubbed.
 * Skipped unless `AI_CONSOLE_LIVE_DRIVER`, `AI_CONSOLE_LIVE_MODEL` and
 * `AI_CONSOLE_LIVE_KEY` are set (and `AI_CONSOLE_LIVE_URL` for an
 * OpenAI-compatible gateway); it spends tokens, so it never runs in CI.
 *
 * It checks what a fake model cannot: that the model calls the Engine tools,
 * that a destructive call waits for the user's approval and runs once
 * approved, and that a full context is summarised by the model mid-turn.
 */
final class LiveModelTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = getenv('AI_CONSOLE_LIVE_DRIVER');
        $model = getenv('AI_CONSOLE_LIVE_MODEL');
        $key = getenv('AI_CONSOLE_LIVE_KEY');
        if (! is_string($driver) || $driver === '' || ! is_string($model) || $model === '' || ! is_string($key) || $key === '') {
            $this->markTestSkipped('Set AI_CONSOLE_LIVE_DRIVER, AI_CONSOLE_LIVE_MODEL and AI_CONSOLE_LIVE_KEY to run against a real model.');
        }
        $url = getenv('AI_CONSOLE_LIVE_URL');

        $this->configureEngine();
        config([
            'ai-console.provider.driver' => $driver,
            'ai-console.provider.model' => $model,
            'ai-console.provider.key' => $key,
            'ai-console.provider.url' => is_string($url) && $url !== '' ? $url : null,
            'ai-console.timeout' => 240,
        ]);
        $this->spyBroadcasts();
        Queue::fake();
        Http::allowStrayRequests(is_string($url) && $url !== '' ? [rtrim($url, '/').'/*'] : null);
        $this->fakePanelMcp(
            [$this->mcpTool('project_list'), $this->mcpTool('app_health_check'), $this->mcpTool('project_restart', destructive: true)],
            results: [
                'project_list' => (string) json_encode(['data' => [['name' => 'shop', 'state' => 'running'], ['name' => 'blog', 'state' => 'running']]]),
                'app_health_check' => 'shop: HTTP 502 Bad Gateway after 1.2 s. blog: HTTP 200 OK.',
                'project_restart' => 'Project restarted. Task 77 completed.',
            ],
        );
    }

    public function test_the_model_checks_the_sites_and_waits_for_approval_before_a_restart(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);

        $this->turn($state, $user, prompt: 'Check which of my sites are down using the tools, then restart the one that is down.');

        $state->refresh();
        $called = array_column(array_filter($this->mcpCalls, fn (array $call): bool => ($call['method'] ?? null) === 'tools/call'), 'params');
        $names = array_column($called, 'name');
        $first = (string) DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->where('role', 'assistant')->orderByDesc('id')->value('content');
        fwrite(STDERR, "\nfirst turn: status {$state->status}, tools called: ".implode(', ', $names)."\nanswer: ".Str::limit($first, 300)."\n");
        $this->assertContains('app_health_check', $names);
        $this->assertNotContains('project_restart', $names, 'A destructive call ran without approval.');
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $state->status);

        $pending = app(ConsoleConversationStore::class)->pendingApprovalsFor($state->id);
        $this->assertNotEmpty($pending);
        $this->assertSame('mcp_tools_project_restart', $pending[0]->tool);

        $decisions = [];
        foreach ($pending as $approval) {
            $decisions[$approval->id] = true;
        }
        $this->turn($state, $user, decisions: $decisions);

        $state->refresh();
        $names = array_column(array_column(array_filter($this->mcpCalls, fn (array $call): bool => ($call['method'] ?? null) === 'tools/call'), 'params'), 'name');
        $answer = (string) DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->where('role', 'assistant')->orderByDesc('id')->value('content');
        fwrite(STDERR, "second turn: status {$state->status}, tools called: ".implode(', ', $names)."\nanswer: ".Str::limit($answer, 400)."\n");
        $this->assertContains('project_restart', $names);
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
        $this->assertNotSame('', trim($answer));
        $this->assertGreaterThan(0, $state->context_tokens, 'The provider reported no usage.');
    }

    public function test_a_long_turn_is_compacted_by_the_model(): void
    {
        // A tiny window: the second step of the turn is already "full".
        config(['ai-console.compaction.context_window' => 1500, 'ai-console.compaction.threshold' => 0.5, 'ai-console.compaction.keep_steps' => 1]);
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);

        $this->turn($state, $user, prompt: 'Work in separate steps, one tool call per step: first call project_list and wait for its result; then call app_health_check and wait for its result; then tell me in one sentence which site is down. Do not restart anything.');

        $state->refresh();
        fwrite(STDERR, "\ncontext tokens: {$state->context_tokens}, compactions: {$state->compactions}\nsummary: ".Str::limit((string) $state->summary, 500)."\n");
        $this->assertGreaterThanOrEqual(1, $state->compactions);
        $this->assertNotSame('', trim((string) $state->summary));
        $this->assertContains('compaction_finished', array_column($this->consoleEvents($state->id), 'type'));
    }

    /**
     * One turn through laravel/ai's queued broadcast, run as the worker runs it.
     *
     * @param  array<string, bool>|null  $decisions
     */
    private function turn(ConsoleConversation $state, User $user, ?string $prompt = null, ?array $decisions = null): void
    {
        $state->refresh();
        $decisions === null
            ? app(Conversations::class)->send($user, $state, (string) $prompt)
            : app(Conversations::class)->decide($user, $state, $decisions);

        $job = unserialize(serialize(Queue::pushed(ConsoleTurnJob::class)->last()));
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }

        $finished = $this->consoleEvents($state->id, 'turn_finished');
        $last = $finished[count($finished) - 1] ?? [];
        if (($last['status'] ?? null) === 'failed') {
            $this->fail('The turn failed: '.json_encode($last['error'] ?? null));
        }
    }
}
