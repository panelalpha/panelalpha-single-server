<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Files\Image;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Messages\UserMessage;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Jobs\CompactConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Runs\StopSignal;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The AI Console API (`/api/ai-console/*`, package `panelalpha/ai-console`):
 * many conversations per user, each reachable only by its owner; a message
 * queues a turn on the long queue.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ConversationsApiTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    /** A 1×1 PNG (the test image has no GD to draw one). */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
    }

    public function test_the_console_state_names_the_model_but_never_the_key(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $response = $this->actingAs($user)->getJson('/api/ai-console');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:17 (new: the AI Console page)
        $response->assertOk()
            ->assertJsonPath('data.provider.driver', 'openai-compatible')
            ->assertJsonPath('data.provider.model', 'test-model')
            ->assertJsonPath('data.provider.has_key', true)
            ->assertJsonPath('data.provider.configured', true)
            ->assertJsonPath('data.can_configure', true);
        $this->assertStringNotContainsString('sk-test', (string) $response->getContent());
        $this->assertContains('deploy-app', array_column((array) $response->json('data.skills'), 'name'));
    }

    public function test_a_single_user_panel_sets_the_model_and_keeps_the_key_encrypted(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $response = $this->actingAs($user)->putJson('/api/ai-console/settings', [
            'driver' => 'anthropic',
            'model' => 'claude-sonnet-5-5',
            'api_key' => 'sk-ant-secret',
        ]);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:17 (new: the AI Console settings)
        $response->assertOk()->assertJsonPath('data.provider.driver', 'anthropic')->assertJsonPath('data.provider.has_key', true);
        $stored = (string) DB::table('settings')->where('name', 'ai-console-api-key')->value('value');
        $this->assertStringStartsWith(Setting::ENCRYPTED_PREFIX, $stored);
        $this->assertSame('sk-ant-secret', Setting::get('ai-console-api-key'));
    }

    public function test_a_message_starts_a_conversation_and_queues_its_turn(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $response = $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'List my projects']);

        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleActivity.vue:60 (new: the AI Console composer)
        $response->assertCreated()->assertJsonPath('data.status', ConsoleConversation::STATUS_QUEUED);
        $id = (string) $response->json('data.id');

        // laravel/ai's own queued broadcast, on the long worker.
        Queue::assertPushedOn('long', ConsoleTurnJob::class, fn (ConsoleTurnJob $job): bool => $job->agent instanceof ConsoleAgent
            && $job->agent->state->id === $id
            && $job->agent->currentConversation() === $id
            && $job->prompt === 'List my projects'
            && $job->connection === 'database-long'
            && $job->invocationId === ConsoleConversation::query()->findOrFail($id)->invocation_id);
        $this->assertSame('New conversation', DB::table('agent_conversations')->where('id', $id)->value('title'));
        $this->assertSame('turn_queued', $this->consoleEvents($id)[0]['type'] ?? null);
    }

    public function test_a_user_sees_and_reaches_only_their_own_conversations(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $first = (string) $this->actingAs($owner)->postJson('/api/ai-console/conversations')->json('data.id');
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $this->actingAs($owner)->postJson('/api/ai-console/conversations');

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:233 (new: the AI Console list)
        $this->actingAs($owner)->getJson('/api/ai-console/conversations')
            ->assertOk()->assertJsonCount(2, 'data'); // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:233 (new)
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:233 (new: the AI Console list)
        $this->actingAs($other)->getJson('/api/ai-console/conversations')
            ->assertOk()->assertJsonCount(0, 'data'); // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:233 (new)
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $this->actingAs($other)->getJson('/api/ai-console/conversations/'.$first)->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:285 (new: the AI Console composer)
        $this->actingAs($other)->postJson('/api/ai-console/conversations/'.$first.'/messages', ['message' => 'hi'])->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:280 (new: the AI Console list)
        $this->actingAs($other)->deleteJson('/api/ai-console/conversations/'.$first)->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_a_conversation_is_renamed_and_deleted_with_its_messages_and_files(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $id = (string) $this->actingAs($user)->post('/api/ai-console/conversations', [
            'message' => 'Why is this broken?',
            'images' => [UploadedFile::fake()->createWithContent('screen.png', (string) base64_decode(self::PNG))],
        ], ['Accept' => 'application/json'])->json('data.id');

        Queue::assertPushed(ConsoleTurnJob::class, fn (ConsoleTurnJob $job): bool => count($job->attachments) === 1
            && str_starts_with((string) ($job->attachments[0]->toArray()['path'] ?? ''), 'ai-console/'.$id.'/upload-'));
        $this->assertCount(1, Storage::disk('local')->allFiles('ai-console/'.$id));

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new: the AI Console list)
        $this->actingAs($user)->patchJson('/api/ai-console/conversations/'.$id, ['title' => 'Broken shop'])
            ->assertOk()->assertJsonPath('data.title', 'Broken shop'); // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:269 (new)

        ConsoleConversation::query()->whereKey($id)->update(['status' => ConsoleConversation::STATUS_IDLE, 'invocation_id' => null]);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:280 (new: the AI Console list)
        $this->actingAs($user)->deleteJson('/api/ai-console/conversations/'.$id)->assertOk();

        $this->assertFalse(ConsoleConversation::query()->whereKey($id)->exists());
        $this->assertFalse(DB::table('agent_conversations')->where('id', $id)->exists());
        $this->assertSame([], Storage::disk('local')->allFiles('ai-console/'.$id));
    }

    public function test_a_second_message_waits_for_the_running_turn(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'one'])->json('data.id');

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:285 (new: the AI Console composer)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/messages', ['message' => 'two'])->assertStatus(409);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:339 (new: the AI Console /compact)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/compact')->assertStatus(409);
        Queue::assertPushed(ConsoleTurnJob::class, 1);
    }

    public function test_stop_ends_a_queued_turn_at_once_and_signals_a_running_one(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'one'])->json('data.id');
        $invocation = (string) ConsoleConversation::query()->findOrFail($id)->invocation_id;

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:333 (new: the AI Console stop button)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/stop')
            ->assertStatus(202)->assertJsonPath('data.status', ConsoleConversation::STATUS_IDLE); // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleActivity.vue:60 (new)

        $this->assertTrue(StopSignal::requested($invocation));
        $this->assertSame('stopped', $this->consoleEvents($id, 'turn_finished')[0]['status'] ?? null);
    }

    public function test_compact_queues_a_compaction(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:339 (new: the AI Console /compact)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/compact')->assertStatus(202);

        Queue::assertPushedOn('long', CompactConsoleConversation::class, fn (CompactConsoleConversation $job): bool => $job->conversationId === $id);
    }

    public function test_a_turn_is_refused_without_a_model(): void
    {
        config(['ai-console.provider.key' => null]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'hi'])->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_retry_sends_the_failed_turn_again_and_keeps_its_message_once(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');
        $state = ConsoleConversation::query()->findOrFail($id);
        $path = ConsoleFiles::directory($id).'/upload-1.png';
        Storage::disk('local')->put($path, (string) base64_decode(self::PNG));
        // The failed turn: its prompt is stored, no answer follows.
        app(ConsoleConversationStore::class)->storeUserMessage($id, $user->getMorphClass(), $user->id, ConsoleAgent::class, new UserMessage('List my projects', [Image::fromStorage($path, 'local')]));
        $state->forceFill(['status' => ConsoleConversation::STATUS_FAILED, 'last_error' => 'The Engine could not be reached.'])->save();

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:297 (new: the AI Console Retry button)
        $response = $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/retry');

        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console-live.ts:328 (new: the AI Console Retry button)
        $response->assertStatus(202)->assertJsonPath('data.invocation_id', $state->refresh()->invocation_id);
        // The stored prompt went back into the new turn, images too; laravel/ai stores it again when the turn runs.
        $this->assertSame(0, DB::table('agent_conversation_messages')->where('conversation_id', $id)->count());
        Queue::assertPushedOn('long', ConsoleTurnJob::class, fn (ConsoleTurnJob $job): bool => $job->prompt === 'List my projects'
            && count($job->attachments) === 1);
        $this->assertSame(ConsoleConversation::STATUS_QUEUED, $state->status);

        // Nothing failed now: nothing to retry.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:297 (new: the AI Console Retry button)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/retry')->assertStatus(409);
    }

    public function test_a_rejection_with_a_reason_hands_the_reason_to_the_model(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');
        // A turn paused on two calls (laravel/ai's stored shape: a pending call carries `approval_reason`).
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid7(), 'conversation_id' => $id, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id,
            'agent' => ConsoleAgent::class, 'role' => 'assistant', 'content' => '', 'attachments' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'paused',
            'steps' => (string) json_encode([['content' => '', 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => [], 'tool_calls' => [
                ['id' => 'call_1', 'name' => 'mcp_tools_project_delete', 'arguments' => ['name' => 'shop'], 'approval_reason' => 'Deletes shop.'],
                ['id' => 'call_2', 'name' => 'mcp_tools_container_project_action', 'arguments' => ['name' => 'blog'], 'approval_reason' => 'Restarts blog.'],
            ]]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ConsoleConversation::query()->whereKey($id)->update(['status' => ConsoleConversation::STATUS_AWAITING_APPROVAL]);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:328 (new: the AI Console approval card)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/approvals', [
            'decisions' => ['call_1' => false, 'call_2' => true],
            'reasons' => ['call_1' => 'Delete the staging copy instead.', 'call_2' => 'ignored: approved'],
        ])->assertStatus(202);

        Queue::assertPushedOn('long', ConsoleTurnJob::class, function (ConsoleTurnJob $job): bool {
            if (! $job->prompt instanceof Decisions) {
                return false;
            }
            $rejected = $job->prompt->get('call_1');
            $approved = $job->prompt->get('call_2');

            return $rejected !== null && $rejected->isRejected() && $rejected->result === 'The user rejected this tool call: Delete the staging copy instead.'
                && $approved !== null && ! $approved->isRejected();
        });

        // Answered: until the job records the decisions the stored turn still lists the calls, but they are no longer the user's.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleActivity.vue:60 (new: the AI Console approval card)
        $detail->assertOk()->assertJsonPath('data.status', ConsoleConversation::STATUS_QUEUED)->assertJsonPath('data.pending_approvals', []);
    }

    public function test_approvals_are_refused_when_nothing_waits(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console list)
        $id = (string) $this->actingAs($user)->postJson('/api/ai-console/conversations')->json('data.id');

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:328 (new: the AI Console approval card)
        $this->actingAs($user)->postJson('/api/ai-console/conversations/'.$id.'/approvals', ['decisions' => ['call_1' => true]])->assertStatus(409);
    }

    public function test_a_guest_reaches_nothing(): void
    {
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $this->getJson('/api/ai-console')->assertUnauthorized();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:233 (new: the AI Console list)
        $this->getJson('/api/ai-console/conversations')->assertUnauthorized();
    }
}
