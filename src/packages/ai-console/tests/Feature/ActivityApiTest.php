<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Responses\Data\ToolCall;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsolePreference;
use PanelAlpha\AiConsole\Models\ConsoleToolDecision;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Activity tab (`GET …/activity`: every tool call of a conversation,
 * newest first, paginated and searchable, with how it ended and how it was
 * let run) and the Files tab (`GET …/files`: the user's uploads and the images
 * tools answered with). A call that ran without asking keeps why from the
 * moment it is judged; an older one has no reason. Only the owner reaches
 * either.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ActivityApiTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Activity']);
    }

    public function test_the_activity_lists_every_call_newest_first_with_how_it_ran(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $this->row($state, $user, 1, 'user');
        $this->row($state, $user, 2, 'assistant', [
            ['id' => 'call_list', 'name' => 'mcp_tools_project_list', 'arguments' => [], 'result' => '[]'],
            ['id' => 'call_ssh', 'name' => 'mcp_tools_ssh_run', 'arguments' => ['name' => 'crm', 'command' => 'ls'], 'approval_reason' => 'Runs ls.', 'result' => 'index.html'],
            ['id' => 'call_write', 'name' => 'mcp_tools_file_write', 'arguments' => ['name' => 'crm', 'path' => 'a.txt', 'content' => str_repeat('x', 1000)],
                'approval_reason' => 'Writes a.txt.', 'result' => 'The user rejected this tool call: Use the staging project', 'denied' => true],
        ]);
        $this->row($state, $user, 3, 'user');
        $this->row($state, $user, 4, 'assistant', [
            ['id' => 'call_allowed', 'name' => 'mcp_tools_ssh_run', 'arguments' => ['name' => 'crm', 'command' => 'pwd'], 'result' => '/app'],
            ['id' => 'call_old', 'name' => 'mcp_tools_project_rebuild', 'arguments' => ['name' => 'crm'], 'result' => 'queued'],
            ['id' => 'call_auto', 'name' => 'panel_site_preview', 'arguments' => ['project' => 'crm'], 'result' => '{"error":"down"}', 'failed' => true],
            ['id' => 'call_wait', 'name' => 'mcp_tools_project_delete', 'arguments' => ['name' => 'crm'], 'approval_reason' => 'Deletes crm.'],
        ]);
        $this->decided($state, 'call_list', ConsoleApprovals::RAN_NOT_NEEDED);
        $this->decided($state, 'call_allowed', ConsoleApprovals::RAN_ALLOWED);
        $this->decided($state, 'call_auto', ConsoleApprovals::RAN_AUTO_APPROVED);
        // A late judgement of a call the user decided on does not change how it ran.
        $this->decided($state, 'call_ssh', ConsoleApprovals::RAN_ALLOWED);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $response = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/activity');

        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleView.vue:326 (new: the AI Console Activity tab)
        $response->assertOk()->assertJsonPath('meta.total', 7)->assertJsonPath('meta.last_page', 1);
        $calls = array_column((array) $response->json('data'), null, 'id');
        $this->assertSame(['call_wait', 'call_auto', 'call_old', 'call_allowed', 'call_write', 'call_ssh', 'call_list'], array_keys($calls));
        $this->assertSame(
            [
                'call_wait' => ['pending', 'waiting'],
                'call_auto' => ['failed', 'auto_approved'],
                'call_old' => ['ok', null],
                'call_allowed' => ['ok', 'allowed'],
                'call_write' => ['rejected', 'rejected'],
                'call_ssh' => ['ok', 'approved'],
                'call_list' => ['ok', 'not_needed'],
            ],
            array_map(static fn (array $call): array => [$call['status'], $call['decision']], $calls),
        );
        $this->assertSame('Use the staging project', $calls['call_write']['reason']);
        $this->assertNull($calls['call_ssh']['reason']);
        $this->assertSame('ssh_run', $calls['call_ssh']['tool']);
        $this->assertSame('panel_site_preview', $calls['call_auto']['tool']);
        $this->assertSame(['name' => 'crm', 'command' => 'ls'], $calls['call_ssh']['arguments']);
        // A long argument comes cut; the call's details read it whole.
        $this->assertLessThan(320, mb_strlen((string) $calls['call_write']['arguments']['content']));
        $this->assertSame(sprintf('0193a000-0000-7000-8000-%012x', 4), $calls['call_old']['message_id']);
        $this->assertNotNull($calls['call_old']['at']);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262-263 (new: the AI Console tool call details)
        $whole = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/messages/'.$calls['call_write']['message_id'].'/tool-calls/call_write');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:152 (new: the AI Console tool call details)
        $whole->assertOk()->assertJsonPath('data.arguments.content', str_repeat('x', 1000));
    }

    public function test_the_activity_pages_and_searches(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $this->row($state, $user, 1, 'user');
        $this->row($state, $user, 2, 'assistant', [
            ['id' => 'call_1', 'name' => 'mcp_tools_project_list', 'arguments' => [], 'result' => '[]'],
            ['id' => 'call_2', 'name' => 'mcp_tools_ssh_run', 'arguments' => ['name' => 'shop', 'command' => 'ls'], 'result' => 'ok'],
            ['id' => 'call_3', 'name' => 'mcp_tools_domain_create', 'arguments' => ['name' => 'shop', 'domain' => 'shop.example.com'], 'result' => 'ok'],
            ['id' => 'call_4', 'name' => 'mcp_tools_file_write', 'arguments' => ['name' => 'blog'], 'approval_reason' => 'Writes.',
                'result' => 'The user rejected this tool call: not on the live site', 'denied' => true],
        ]);
        $base = '/api/ai-console/conversations/'.$state->id.'/activity';

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $second = $this->actingAs($user)->getJson($base.'?per_page=3&page=2');
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleActivity.vue:211-212 (new: the AI Console Activity tab)
        $second->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.current_page', 2);
        $this->assertSame(['call_1'], array_column((array) $second->json('data'), 'id'));

        // By the tool, an argument, or the reason of a rejection; every word must match.
        foreach (['ssh' => ['call_2'], 'shop' => ['call_3', 'call_2'], 'SHOP domain' => ['call_3'], 'live site' => ['call_4'], 'nothing' => []] as $search => $ids) {
            // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab, search)
            $found = $this->actingAs($user)->getJson($base.'?search='.rawurlencode($search));
            // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleView.vue:326 (new: the AI Console Activity tab, search)
            $found->assertOk()->assertJsonPath('meta.total', count($ids));
            $this->assertSame($ids, array_column((array) $found->json('data'), 'id'), $search);
        }

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $this->actingAs($user)->getJson($base.'?per_page=1000')->assertStatus(422);
    }

    public function test_a_call_that_runs_without_asking_keeps_why(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list'), $this->mcpTool('ssh_run', destructive: true)]);

        // The policy does not ask for a read.
        $read = $this->turn($user, 'project_list');
        // The tool is allowed for the conversation.
        $allowed = app(Conversations::class)->create($user);
        $allowed->forceFill(['allowed_tools' => ['ssh_run']])->save();
        $this->turn($user, 'ssh_run', $allowed);
        // The user's auto-approve.
        ConsolePreference::setAutoApprove($user->id, true);
        $auto = $this->turn($user, 'ssh_run');
        // A call that asks keeps nothing: the user's decision is in the stored message.
        ConsolePreference::setAutoApprove($user->id, false);
        $asks = $this->turn($user, 'ssh_run');
        $this->assertSame(ConsoleConversation::STATUS_AWAITING_APPROVAL, $asks->status);

        $this->assertSame(ConsoleApprovals::RAN_NOT_NEEDED, $this->decisionOf($read, 'call_project_list'));
        $this->assertSame(ConsoleApprovals::RAN_ALLOWED, $this->decisionOf($allowed, 'call_ssh_run'));
        $this->assertSame(ConsoleApprovals::RAN_AUTO_APPROVED, $this->decisionOf($auto, 'call_ssh_run'));
        $this->assertNull($this->decisionOf($asks, 'call_ssh_run'));

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $activity = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$auto->id.'/activity');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:169-175 (new: the AI Console Activity tab)
        $activity->assertOk()->assertJsonPath('data.0.id', 'call_ssh_run')->assertJsonPath('data.0.decision', 'auto_approved')->assertJsonPath('data.0.status', 'ok');
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $waiting = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$asks->id.'/activity');
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:174-175 (new: the AI Console Activity tab)
        $waiting->assertOk()->assertJsonPath('data.0.decision', 'waiting')->assertJsonPath('data.0.status', 'pending');

        // The decisions go with their conversation.
        app(Conversations::class)->delete($auto);
        $this->assertSame(0, ConsoleToolDecision::query()->where('conversation_id', $auto->id)->count());
    }

    public function test_the_files_are_the_uploads_and_the_tool_images(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $upload = 'upload-0193a000-0000-7000-8000-000000000001.png';
        $preview = 'tool-0193a000-0000-7000-8000-000000000002.png';
        $gone = 'tool-0193a000-0000-7000-8000-000000000003.png';
        $directory = ConsoleFiles::directory($state->id);
        Storage::disk('local')->put($directory.'/'.$upload, 'png');
        Storage::disk('local')->put($directory.'/'.$preview, 'png');

        $this->row($state, $user, 1, 'user', [], [['type' => 'stored-image', 'path' => $directory.'/'.$upload, 'disk' => 'local'], ['path' => 'ai-console/other/'.$upload]]);
        $this->row($state, $user, 2, 'assistant', [
            ['id' => 'call_shot', 'name' => 'panel_site_preview', 'arguments' => ['project' => 'crm'], 'result' => "{\"ok\":true}\n\n[image:{$preview}]\n[image:{$gone}]"],
        ]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:362 (new: the AI Console Files tab)
        $response = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/files');

        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:363 (new: the AI Console Files tab)
        $response->assertOk()->assertJsonCount(2, 'data');
        $files = (array) $response->json('data');
        $this->assertSame([$preview, $upload], array_column($files, 'name'));
        $this->assertSame(['tool', 'upload'], array_column($files, 'source'));
        $this->assertSame('panel_site_preview', $files[0]['tool']);
        $this->assertSame('call_shot', $files[0]['tool_call_id']);
        $this->assertNull($files[1]['tool']);
        $this->assertSame('/api/ai-console/conversations/'.$state->id.'/files/'.$preview, $files[0]['url']);

        // The download is the conversation's own file route.
        // CA: src/frontend/client-area/src/views/ai-console/AiConsoleFiles.vue:70 (new: the AI Console Files tab, download)
        $this->actingAs($user)->get($files[1]['url'])->assertOk();
    }

    public function test_the_activity_and_the_files_are_the_owners_alone(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $state = app(Conversations::class)->create($owner);
        $this->row($state, $owner, 1, 'user');
        $this->row($state, $owner, 2, 'assistant', [['id' => 'call_1', 'name' => 'mcp_tools_project_list', 'arguments' => [], 'result' => '[]']]);
        $base = '/api/ai-console/conversations/'.$state->id;

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $this->actingAs($other)->getJson($base.'/activity')->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:362 (new: the AI Console Files tab)
        $this->actingAs($other)->getJson($base.'/files')->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $this->actingAs($owner)->getJson($base.'/activity')->assertOk();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:362 (new: the AI Console Files tab)
        $this->actingAs($owner)->getJson($base.'/files')->assertOk();

        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:356 (new: the AI Console Activity tab)
        $this->getJson($base.'/activity')->assertUnauthorized();
    }

    /** One turn in which the model calls the tool (a new conversation unless one is given). */
    private function turn(User $user, string $tool, ?ConsoleConversation $state = null): ConsoleConversation
    {
        $state ??= app(Conversations::class)->create($user);
        ConsoleAgent::fake([new ToolCall('call_'.$tool, 'mcp_tools_'.$tool, ['name' => 'crm']), 'Done.']);
        app(Conversations::class)->send($user, $state, 'Run '.$tool);
        $job = Queue::pushed(ConsoleTurnJob::class)->last();
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        $job = unserialize(serialize($job));
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }

        return $state->refresh();
    }

    private function decisionOf(ConsoleConversation $state, string $callId): ?string
    {
        $decision = ConsoleToolDecision::query()->where('conversation_id', $state->id)->where('tool_call_id', $callId)->value('decision');

        return is_string($decision) ? $decision : null;
    }

    private function decided(ConsoleConversation $state, string $callId, string $decision): void
    {
        ConsoleToolDecision::query()->create(['conversation_id' => $state->id, 'tool_call_id' => $callId, 'decision' => $decision]);
    }

    /**
     * A stored laravel/ai row with these tool calls in one step; the ids sort as laravel/ai's uuid7 do (by time).
     *
     * @param  list<array<string, mixed>>  $calls
     * @param  list<array<string, mixed>>  $attachments
     */
    private function row(ConsoleConversation $state, User $user, int $n, string $role, array $calls = [], array $attachments = []): string
    {
        $id = sprintf('0193a000-0000-7000-8000-%012x', $n);
        DB::table('agent_conversation_messages')->insert([
            'id' => $id, 'conversation_id' => $state->id, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id,
            'agent' => ConsoleAgent::class, 'role' => $role, 'content' => $role.' '.$n, 'attachments' => (string) json_encode($attachments),
            'steps' => (string) json_encode($calls === [] ? [] : [['content' => '', 'reasoning' => '', 'tool_calls' => $calls]]),
            'usage' => '[]', 'meta' => '[]', 'status' => 'completed',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
