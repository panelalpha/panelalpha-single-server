<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Responses\Data\ToolCall;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * "Allow for this chat": an approved call's tools run without asking for the
 * rest of the conversation (`allowed_tools`), except the tools that always ask
 * (`ai-console.approvals.never_grant`); the user revokes a grant with the
 * conversation's PATCH. Only the owner reaches either.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ToolGrantsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Shell']);
    }

    public function test_an_allowed_tool_runs_without_a_pause_on_its_next_call(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('ssh_run', destructive: true)], results: ['ssh_run' => '{"exit_code":0,"output":"index.html"}']);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');
        $this->pauseOn($id, $user, [['id' => 'call_1', 'name' => 'mcp_tools_ssh_run', 'arguments' => ['name' => 'crm', 'command' => 'ls'], 'approval_reason' => 'Runs ls.']]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console approval card)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleApprovalCard.vue:95 (new: the AI Console approval card)
        $detail->assertOk()->assertJsonPath('data.pending_approvals.0.grantable', true)->assertJsonPath('data.allowed_tools', []);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:328 (new: the AI Console approval card, Allow for this chat)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/approvals', [
            'decisions' => ['call_1' => true],
            'allow' => ['call_1'],
        ])->assertStatus(202);
        $this->assertSame(['ssh_run'], ConsoleConversation::query()->findOrFail($id)->allowedTools());
        Queue::assertPushed(ConsoleTurnJob::class);
        // The grant keeps the time it was made (the Permissions tab shows it).
        $grants = ConsoleConversation::query()->findOrFail($id)->toolGrants();
        $this->assertSame('ssh_run', $grants[0]['tool']);
        $this->assertNotNull($grants[0]['granted_at']);
        $this->assertEqualsWithDelta(now()->getTimestamp(), strtotime((string) $grants[0]['granted_at']), 5);

        // The next turn's call of the same tool runs at once.
        $this->resetTurn($id);
        ConsoleAgent::fake([new ToolCall('call_2', 'mcp_tools_ssh_run', ['name' => 'crm', 'command' => 'cd project && ls']), 'There is an index.html.']);
        $state = ConsoleConversation::query()->findOrFail($id);
        app(Conversations::class)->send($user, $state, 'What is in the project?');
        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
        $this->assertSame('completed', $this->consoleEvents($id, 'turn_finished')[0]['status'] ?? null);
        $this->assertSame(['ssh_run'], $this->calledTools());

        // A conversation without the grant still asks.
        $other = app(Conversations::class)->create($user);
        ConsoleAgent::fake([new ToolCall('call_3', 'mcp_tools_ssh_run', ['name' => 'crm', 'command' => 'ls']), 'never']);
        app(Conversations::class)->send($user, $other, 'And here?');
        $this->runQueuedTurn();
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $other->refresh()->status);
        $this->assertSame(['ssh_run'], $this->calledTools());
    }

    public function test_execute_tools_asks_when_a_tool_it_runs_is_destructive_or_unknown(): void
    {
        $user = User::factory()->create();
        // The Engine loads only its discovery tools; `search_tools` answers the others with their annotations.
        $this->fakePanelMcp([$this->mcpTool('search_tools'), $this->mcpTool('execute_tools')], results: [
            // Engine: core/vendor/laravel/mcp/src/Server/Tools/ToolSearch.php:89 (search_tools answers each tool with its annotations)
            'search_tools' => (string) json_encode(['ok' => true, 'tools' => [
                ['name' => 'ssh_run', 'description' => 'Run a shell command', 'inputSchema' => ['type' => 'object'], 'annotations' => ['destructiveHint' => true]],
                ['name' => 'file_list', 'description' => 'List files', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]],
            ]]),
            'execute_tools' => '{"ok":true,"results":[]}',
        ]);
        $turn = function (string $inner) use ($user): ConsoleConversation {
            $state = app(Conversations::class)->create($user);
            ConsoleAgent::fake([new ToolCall('call_'.$inner, 'mcp_tools_execute_tools', ['calls' => [['name' => $inner, 'arguments' => ['name' => 'crm']]]]), 'Done.']);
            app(Conversations::class)->send($user, $state, 'Run '.$inner);
            $this->runQueuedTurn();

            return $state->refresh();
        };

        // A shell command through `execute_tools` waits for the user, as `ssh_run` itself does.
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $turn('ssh_run')->status);
        $this->assertNotContains('execute_tools', $this->calledTools());
        // A read-only tool runs.
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $turn('file_list')->status);
        $this->assertContains('execute_tools', $this->calledTools());
        // A tool the Engine did not describe asks.
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $turn('mystery_tool')->status);
    }

    public function test_a_tool_that_always_asks_cannot_be_allowed(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');
        $this->pauseOn($id, $user, [
            ['id' => 'call_1', 'name' => 'mcp_tools_project_delete', 'arguments' => ['name' => 'shop'], 'approval_reason' => 'Deletes shop.'],
            // `execute_tools` reaches a tool that always asks.
            ['id' => 'call_2', 'name' => 'mcp_tools_execute_tools', 'arguments' => ['calls' => [['name' => 'file_list', 'arguments' => ['name' => 'shop']], ['name' => 'backup_restore', 'arguments' => ['name' => 'shop']]]], 'approval_reason' => 'Restores shop.'],
            ['id' => 'call_3', 'name' => 'mcp_tools_file_write', 'arguments' => ['name' => 'shop', 'path' => 'project/index.html', 'contents' => 'hi'], 'approval_reason' => 'Writes a file.'],
        ]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console approval card)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleApprovalCard.vue:95 (new: the AI Console approval card)
        $detail->assertJsonPath('data.pending_approvals.0.grantable', false)
            ->assertJsonPath('data.pending_approvals.1.grantable', false)
            ->assertJsonPath('data.pending_approvals.2.grantable', true);

        foreach ([
            ['decisions' => ['call_1' => true], 'allow' => ['call_1']],
            ['decisions' => ['call_2' => true], 'allow' => ['call_2']],
            // Only a call approved now is allowed.
            ['decisions' => ['call_3' => false], 'allow' => ['call_3']],
            ['decisions' => ['call_3' => true], 'allow' => ['call_9']],
        ] as $body) {
            // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:328 (new: the AI Console approval card, Allow for this chat)
            $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/approvals', $body)->assertStatus(422);
        }

        Queue::assertNotPushed(ConsoleTurnJob::class);
        $this->assertSame([], ConsoleConversation::query()->findOrFail($id)->allowedTools());
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, ConsoleConversation::query()->findOrFail($id)->status);
    }

    public function test_execute_tools_grants_the_tools_it_runs(): void
    {
        // laravel/mcp's `execute_tools` body: {calls: [{name, arguments}]}.
        $arguments = ['calls' => [['name' => 'ssh_run', 'arguments' => ['name' => 'crm', 'command' => 'ls']], ['name' => 'file_list', 'arguments' => ['name' => 'crm']]]];
        $grant = ConsoleApprovals::grantNames('mcp_tools_execute_tools', $arguments);

        $this->assertSame(['ssh_run', 'file_list'], $grant);
        $this->assertSame(['ssh_run'], ConsoleApprovals::grantNames('mcp_tools_ssh_run', ['name' => 'crm']));
        $this->assertSame(['panel_project_create_git'], ConsoleApprovals::grantNames('panel_project_create_git', []));
        $this->assertSame([], ConsoleApprovals::grantNames('mcp_tools_execute_tools', []));
        $this->assertFalse(ConsoleApprovals::grantable([]));

        // A call is let through only when every tool it runs is allowed.
        $names = ConsoleApprovals::callNames('mcp_tools_execute_tools', $arguments);
        $this->assertFalse(ConsoleApprovals::forCall('execute_tools', true, $names, $grant, ['file_list', 'ssh_run']));
        $this->assertNotFalse(ConsoleApprovals::forCall('execute_tools', true, $names, $grant, ['ssh_run']));
        // A tool that always asks is never let through by a grant.
        $this->assertNotFalse(ConsoleApprovals::forCall('project_delete', true, ['project_delete'], ['project_delete'], ['project_delete']));
    }

    public function test_the_user_revokes_a_grant(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');
        // `file_write` was allowed before the grant times were kept: it has none.
        ConsoleConversation::query()->whereKey($id)->update([
            'allowed_tools' => json_encode(['ssh_run', 'file_write']),
            'allowed_tools_at' => json_encode(['ssh_run' => '2026-11-27T10:00:00+00:00']),
        ]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console Permissions tab)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleView.vue:304 (new: the AI Console Permissions tab)
        $detail->assertOk()->assertJsonPath('data.allowed_tool_grants', [
            ['tool' => 'ssh_run', 'granted_at' => '2026-11-27T10:00:00+00:00'],
            ['tool' => 'file_write', 'granted_at' => null],
        ]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console allowed tools)
        $response = $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, ['allowed_tools' => ['file_write']]);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleView.vue:36 (new: the AI Console allowed tools)
        $response->assertOk()->assertJsonPath('data.allowed_tools', ['file_write']);
        $this->assertNull(ConsoleConversation::query()->findOrFail($id)->allowed_tools_at);
        $this->assertSame(['file_write'], ConsoleConversation::query()->findOrFail($id)->allowedTools());

        // Only a revoke: a tool the conversation does not allow cannot be added here.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console allowed tools)
        $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, ['allowed_tools' => ['file_write', 'ssh_run']])->assertStatus(422);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console allowed tools)
        $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, ['allowed_tools' => []])->assertOk();
        $this->assertSame([], ConsoleConversation::query()->findOrFail($id)->allowedTools());

        // The rename still needs its title.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console rename)
        $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, [])->assertStatus(422);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console rename)
        $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, ['title' => 'Shell work'])->assertOk();
    }

    public function test_another_users_conversation_is_not_found(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($alice)->postJson('/api/ai-console/conversations')->json('data.id');
        ConsoleConversation::query()->whereKey($id)->update(['allowed_tools' => json_encode(['ssh_run'])]);
        $this->pauseOn($id, $alice, [['id' => 'call_1', 'name' => 'mcp_tools_ssh_run', 'arguments' => ['name' => 'crm', 'command' => 'ls'], 'approval_reason' => 'Runs ls.']]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console allowed tools)
        $this->actingAs($bob)->patchJson('/api/ai-console/conversations/'.$id, ['allowed_tools' => []])->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:328 (new: the AI Console approval card, Allow for this chat)
        $this->actingAs($bob)->postJson('/api/ai-console/conversations/'.$id.'/approvals', ['decisions' => ['call_1' => true], 'allow' => ['call_1']])->assertNotFound();

        $this->assertSame(['ssh_run'], ConsoleConversation::query()->findOrFail($id)->allowedTools());
    }

    /**
     * A turn paused on these calls (laravel/ai's stored shape: a pending call carries `approval_reason`).
     *
     * @param  list<array<string, mixed>>  $calls
     */
    private function pauseOn(string $id, User $user, array $calls): void
    {
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(), 'conversation_id' => $id, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id,
            'agent' => ConsoleAgent::class, 'role' => 'assistant', 'content' => '', 'attachments' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'paused',
            'steps' => (string) json_encode([['content' => '', 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => [], 'tool_calls' => $calls]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ConsoleConversation::query()->whereKey($id)->update(['status' => ConsoleConversation::STATUS_AWAITING_APPROVAL]);
    }

    /** Leave the paused turn behind, as if its continuation had run: the conversation is idle again. */
    private function resetTurn(string $id): void
    {
        DB::table('agent_conversation_messages')->where('conversation_id', $id)->delete();
        ConsoleConversation::query()->whereKey($id)->update(['status' => ConsoleConversation::STATUS_IDLE, 'invocation_id' => null]);
    }

    /**
     * The Engine tools the console called (`tools/call`), in order.
     *
     * @return list<string>
     */
    private function calledTools(): array
    {
        $names = [];
        foreach ($this->mcpCalls as $call) {
            if (($call['method'] ?? null) === 'tools/call') {
                $names[] = (string) ($call['params']['name'] ?? '');
            }
        }

        return $names;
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
