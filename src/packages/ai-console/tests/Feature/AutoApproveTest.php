<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request as ToolRequest;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsolePreference;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Tools\CreateGitProject;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Auto-approve, the user's own console preference (`ai_console_preferences`):
 * with it on, every tool call of their conversations runs without an approval
 * card – deletes and restores too. It is read at call time, so a toggle
 * counts for the next call; another user's preference never applies.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class AutoApproveTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Changes']);
    }

    public function test_the_console_state_carries_the_preference_and_the_user_sets_it(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $state = $this->actingAs($user)->getJson('/api/ai-console');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:15 (new: the AI Console settings menu, Auto-approve)
        $state->assertOk()->assertJsonPath('data.preferences.auto_approve', false);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:228 (new: the AI Console settings menu, Auto-approve)
        $response = $this->actingAs($user)->putJson('/api/ai-console/preferences', ['auto_approve' => true]);
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:143 (new: the AI Console settings menu, Auto-approve)
        $response->assertOk()->assertJsonPath('data.auto_approve', true);
        $this->assertTrue(ConsolePreference::autoApprove($user->id));

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $again = $this->actingAs($user)->getJson('/api/ai-console');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:15 (new: the AI Console settings menu, Auto-approve)
        $again->assertJsonPath('data.preferences.auto_approve', true);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:228 (new: the AI Console settings menu, Auto-approve)
        $off = $this->actingAs($user)->putJson('/api/ai-console/preferences', ['auto_approve' => false]);
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:143 (new: the AI Console settings menu, Auto-approve)
        $off->assertOk()->assertJsonPath('data.auto_approve', false);
        $this->assertFalse(ConsolePreference::autoApprove($user->id));
        $this->assertSame(1, ConsolePreference::query()->count());
    }

    public function test_the_preference_is_validated_and_needs_a_signed_in_user(): void
    {
        $user = User::factory()->create();

        foreach ([[], ['auto_approve' => 'maybe'], ['auto_approve' => null], ['auto_approve' => ['yes']]] as $body) {
            // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:228 (new: the AI Console settings menu, Auto-approve)
            $refused = $this->actingAs($user)->putJson('/api/ai-console/preferences', $body);
            // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:147 (new: the AI Console settings menu, Auto-approve)
            $refused->assertStatus(422)->assertJsonValidationErrors('auto_approve');
        }
        $this->assertSame(0, ConsolePreference::query()->count());

        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:228 (new: the AI Console settings menu, Auto-approve)
        $this->putJson('/api/ai-console/preferences', ['auto_approve' => true])->assertUnauthorized();
    }

    public function test_with_auto_approve_every_call_runs_without_a_pause_and_turning_it_off_asks_again(): void
    {
        $user = User::factory()->create();
        ConsolePreference::setAutoApprove($user->id, true);
        $this->fakePanelMcp([
            $this->mcpTool('ssh_run', destructive: true),
            $this->mcpTool('file_write', destructive: true),
            $this->mcpTool('project_rebuild', destructive: true),
            $this->mcpTool('project_delete', destructive: true),
            $this->mcpTool('backup_restore', destructive: true),
        ]);

        foreach (['ssh_run', 'file_write', 'project_rebuild', 'project_delete', 'backup_restore'] as $tool) {
            $state = $this->turn($user, $tool);
            $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status, $tool.' ran without asking');
            $this->assertSame('completed', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
            $called = $this->calledTools();
            $this->assertSame($tool, end($called));
        }

        // In `always` mode too, and through `execute_tools` with a tool the Engine did not describe.
        config(['ai-console.approvals.mode' => ConsoleApprovals::ALWAYS]);
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $this->turn($user, 'ssh_run')->status);
        $names = ConsoleApprovals::callNames('mcp_tools_execute_tools', ['calls' => [['name' => 'mystery_tool']]]);
        $this->assertFalse(ConsoleApprovals::forCall('mystery_tool', true, $names, ['mystery_tool'], [], autoApprove: true));
        config(['ai-console.approvals.mode' => ConsoleApprovals::DESTRUCTIVE]);

        // Off again: the next calls wait for the user.
        ConsolePreference::setAutoApprove($user->id, false);
        $called = count($this->calledTools());
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $this->turn($user, 'ssh_run')->status);
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $this->turn($user, 'project_delete')->status);
        $this->assertCount($called, $this->calledTools());
    }

    public function test_a_toggle_counts_for_the_next_call_of_the_same_conversation(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $grants = new ToolGrants($state->id);
        $create = new CreateGitProject($user, $grants);
        $request = new ToolRequest(['repo_url' => 'https://github.com/acme/crm']);
        config(['ai-console.approvals.mode' => ConsoleApprovals::ALWAYS]);

        $this->assertFalse($grants->autoApprove());
        $this->assertNotNull($create->shouldRequestApproval($request));

        ConsolePreference::setAutoApprove($user->id, true);
        $this->assertTrue($grants->autoApprove());
        $this->assertNull($create->shouldRequestApproval($request));

        ConsolePreference::setAutoApprove($user->id, false);
        $this->assertNotNull($create->shouldRequestApproval($request));

        // `never` stays never.
        config(['ai-console.approvals.mode' => ConsoleApprovals::NEVER]);
        $this->assertNull($create->shouldRequestApproval($request));
    }

    public function test_another_users_preference_does_not_apply(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        ConsolePreference::setAutoApprove($bob->id, true);
        $this->fakePanelMcp([$this->mcpTool('ssh_run', destructive: true)]);

        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $this->turn($alice, 'ssh_run')->status);
        $this->assertSame([], $this->calledTools());
        $this->assertFalse(ConsolePreference::autoApprove($alice->id));

        // Bob's own write leaves Alice's preference alone.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:228 (new: the AI Console settings menu, Auto-approve)
        $this->actingAs($bob)->putJson('/api/ai-console/preferences', ['auto_approve' => true])->assertOk();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $state = $this->actingAs($alice)->getJson('/api/ai-console');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:15 (new: the AI Console settings menu, Auto-approve)
        $state->assertJsonPath('data.preferences.auto_approve', false);
    }

    public function test_the_agent_is_told_not_to_ask_and_to_say_what_it_changed(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('ssh_run', destructive: true)]);
        ConsolePreference::setAutoApprove($user->id, true);
        ConsoleAgent::fake(['Done.']);

        $state = app(Conversations::class)->create($user);
        app(Conversations::class)->send($user, $state, 'Clean up the old files.');
        $this->runQueuedTurn();

        ConsoleAgent::assertPrompted(static function (AgentPrompt $prompt): bool {
            $instructions = (string) $prompt->agent->instructions();

            return str_contains($instructions, 'auto-approve')
                && str_contains($instructions, 'without asking for a confirmation in the chat')
                && str_contains($instructions, 'say plainly what you')
                && ! str_contains($instructions, 'The user approves the first one');
        });
    }

    /** One turn in a new conversation in which the model calls the tool. */
    private function turn(User $user, string $tool): ConsoleConversation
    {
        $state = app(Conversations::class)->create($user);
        ConsoleAgent::fake([new ToolCall('call_'.$tool, 'mcp_tools_'.$tool, ['name' => 'crm']), 'Done.']);
        app(Conversations::class)->send($user, $state, 'Run '.$tool);
        $this->runQueuedTurn();

        return $state->refresh();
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
