<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Http\ConversationPresenter;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use Tests\TestCase;

/**
 * A long conversation is read page by page: the detail carries the newest
 * rows (starting at a user message, so an answer is never cut from its
 * question) and a cursor, `GET …/messages?before=<cursor>` the older pages,
 * and each compaction comes with the page holding the row it ran through.
 * Tool results are clipped in the pages; `GET …/tool-calls/{call}` answers a
 * whole one. Everything is the owner's alone.
 *
 * The endpoints are new: no legacy Client Area page calls them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ThreadPagingTest extends TestCase
{
    use AiConsoleFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
        Queue::fake();
    }

    public function test_the_detail_carries_the_newest_page_and_never_starts_mid_turn(): void
    {
        [$user, $state] = $this->conversation();
        // 41 rows, user on the odd ones: the newest 30 would start at an answer (row 12), so the page reaches back to row 11.
        $ids = $this->turns($state, $user, 41);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();

        $this->assertSame(array_slice($ids, 10), $this->ids($detail, 'data.messages'));
        $this->assertSame('user', $detail->json('data.messages.0.role'));
        $this->assertTrue($detail->json('data.has_more'));
        $this->assertSame($ids[10], $detail->json('data.cursor'));
        // The header counts every stored message, not the page.
        $this->assertSame(41, $detail->json('data.message_count'));

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $older = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/messages?before='.$ids[10])->assertOk();

        $this->assertSame(array_slice($ids, 0, 10), $this->ids($older, 'data.messages'));
        $this->assertFalse($older->json('data.has_more'));
        $this->assertSame($ids[0], $older->json('data.cursor'));
    }

    public function test_an_older_page_takes_its_limit_and_reaches_back_to_the_question(): void
    {
        [$user, $state] = $this->conversation();
        $ids = $this->turns($state, $user, 20);
        $url = '/api/ai-console/conversations/'.$state->id.'/messages?before='.$ids[10];

        // Rows 7-10 (1-based): 4 rows start at a user message.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $four = $this->actingAs($user)->getJson($url.'&limit=4')->assertOk();
        // 3 rows would start at an answer (row 8): the page takes row 7 too.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $three = $this->actingAs($user)->getJson($url.'&limit=3')->assertOk();
        // Before the first row there is nothing.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $none = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/messages?before='.$ids[0])->assertOk();

        $this->assertSame(array_slice($ids, 6, 4), $this->ids($four, 'data.messages'));
        $this->assertTrue($four->json('data.has_more'));
        $this->assertSame(array_slice($ids, 6, 4), $this->ids($three, 'data.messages'));
        $this->assertSame($ids[6], $three->json('data.cursor'));
        $this->assertSame([], $none->json('data.messages'));
        $this->assertFalse($none->json('data.has_more'));
        $this->assertNull($none->json('data.cursor'));
    }

    public function test_a_page_never_ends_without_its_first_question_when_only_answers_follow(): void
    {
        [$user, $state] = $this->conversation();
        // One question answered by many rows (a turn resumed after approvals stores several answers).
        $ids = [$this->row($state, $user, 1, 'user')];
        for ($n = 2; $n <= 40; $n++) {
            $ids[] = $this->row($state, $user, $n, 'assistant');
        }

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();

        $this->assertSame($ids, $this->ids($detail, 'data.messages'));
        $this->assertFalse($detail->json('data.has_more'));
    }

    public function test_each_compaction_comes_with_the_page_of_the_row_it_ran_through(): void
    {
        [$user, $state] = $this->conversation();
        $ids = $this->turns($state, $user, 41);
        $early = $this->compaction($state, $ids[4]);
        $late = $this->compaction($state, $ids[29]);
        $unplaced = $this->compaction($state, null);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $older = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id.'/messages?before='.$detail->json('data.cursor'))->assertOk();

        $this->assertSame([$late->id], array_column((array) $detail->json('data.compactions'), 'id'));
        $this->assertSame($ids[29], $detail->json('data.compactions.0.through_message_id'));
        $this->assertSame([$early->id, $unplaced->id], array_column((array) $older->json('data.compactions'), 'id'));
        // Each entry as the thread renders it (`ConversationCompaction` of the client area).
        $this->assertSame([
            'id' => $late->id, 'trigger' => Compaction::TRIGGER_AUTO, 'through_message_id' => $ids[29], 'tokens_before' => 1000,
            'messages_compacted' => 4, 'summary' => 'Earlier work.', 'created_at' => '2026-11-20T10:00:00+00:00',
        ], $detail->json('data.compactions.0'));
    }

    public function test_tool_results_are_clipped_in_a_page_and_read_whole_on_request(): void
    {
        [$user, $state] = $this->conversation();
        $long = str_repeat('log line ', 600);
        $huge = str_repeat('é', 150000);
        $content = str_repeat('<p>menu</p>', 400);
        $this->row($state, $user, 1, 'user');
        $answer = $this->row($state, $user, 2, 'assistant', [[
            'content' => '', 'reasoning' => '', 'tool_calls' => [
                ['id' => 'call_long', 'name' => 'mcp_tools_container_service_logs', 'arguments' => ['name' => 'shop'], 'result' => $long],
                ['id' => 'call_short', 'name' => 'mcp_tools_project_get', 'arguments' => ['name' => 'shop'], 'result' => '{"ok":true}'],
                ['id' => 'call_huge', 'name' => 'mcp_tools_file_read', 'arguments' => ['path' => 'big.txt'], 'result' => $huge],
                ['id' => 'call_write', 'name' => 'mcp_tools_file_write', 'arguments' => ['path' => 'index.html', 'content' => $content], 'result' => 'written'],
            ],
        ]]);
        $base = '/api/ai-console/conversations/'.$state->id.'/messages/'.$answer.'/tool-calls/';

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262-264 (new: the AI Console tool call details)
        $whole = $this->actingAs($user)->getJson($base.'call_long')->assertOk();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262-264 (new: the AI Console tool call details)
        $capped = $this->actingAs($user)->getJson($base.'call_huge')->assertOk();

        $calls = (array) $detail->json('data.messages.1.steps.0.tool_calls');
        $this->assertSame(ConversationPresenter::RESULT_CHARS, mb_strlen((string) $calls[0]['result']));
        $this->assertTrue($calls[0]['result_truncated']);
        $this->assertSame('{"ok":true}', $calls[1]['result']);
        $this->assertFalse($calls[1]['result_truncated']);
        // Arguments are never clipped (an `ask_user` card and a written file read them whole).
        $this->assertSame($content, $calls[3]['arguments']['content']);

        $this->assertSame(['id' => 'call_long', 'tool' => 'container_service_logs', 'arguments' => ['name' => 'shop'], 'result' => $long, 'result_truncated' => false, 'images' => []], $whole->json('data'));
        $this->assertSame(ConversationPresenter::FULL_RESULT_BYTES, strlen((string) $capped->json('data.result')));
        $this->assertTrue(mb_check_encoding((string) $capped->json('data.result'), 'UTF-8'));
        $this->assertTrue($capped->json('data.result_truncated'));
        $this->assertLessThan(20000, strlen((string) $detail->getContent()) - strlen($content));
    }

    public function test_pages_and_tool_calls_are_the_owners_alone(): void
    {
        [$user, $state] = $this->conversation();
        $other = User::factory()->create();
        $this->row($state, $user, 1, 'user');
        $answer = $this->row($state, $user, 2, 'assistant', [['content' => '', 'reasoning' => '', 'tool_calls' => [
            ['id' => 'call_1', 'name' => 'mcp_tools_project_list', 'arguments' => [], 'result' => '[]'],
        ]]]);
        $second = app(Conversations::class)->create($user);
        $base = '/api/ai-console/conversations/'.$state->id;

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $this->actingAs($other)->getJson($base.'/messages?before='.$answer)->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262 (new: the AI Console tool call details)
        $this->actingAs($other)->getJson($base.'/messages/'.$answer.'/tool-calls/call_1')->assertNotFound();
        // The message of one conversation is not reached through another one of the same user.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262-263 (new: the AI Console tool call details)
        $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$second->id.'/messages/'.$answer.'/tool-calls/call_1')->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262 (new: the AI Console tool call details)
        $this->actingAs($user)->getJson($base.'/messages/'.$answer.'/tool-calls/call_nope')->assertNotFound();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:262 (new: the AI Console tool call details)
        $this->actingAs($user)->getJson($base.'/messages/'.$answer.'/tool-calls/call_1')->assertOk();
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:256 (new: the AI Console thread, earlier messages)
        $this->actingAs($user)->getJson($base.'/messages?before=not-a-message')->assertStatus(422);
    }

    /**
     * @return array{User, ConsoleConversation}
     */
    private function conversation(): array
    {
        $user = User::factory()->create();

        return [$user, app(Conversations::class)->create($user)];
    }

    /**
     * Rows alternating user (odd) and assistant (even) messages.
     *
     * @return list<string>
     */
    private function turns(ConsoleConversation $state, User $user, int $rows): array
    {
        $ids = [];
        for ($n = 1; $n <= $rows; $n++) {
            $ids[] = $this->row($state, $user, $n, $n % 2 === 1 ? 'user' : 'assistant');
        }

        return $ids;
    }

    /**
     * A stored laravel/ai row; the ids sort as laravel/ai's uuid7 do (by time).
     *
     * @param  list<array<string, mixed>>  $steps
     */
    private function row(ConsoleConversation $state, User $user, int $n, string $role, array $steps = []): string
    {
        $id = sprintf('0193a000-0000-7000-8000-%012x', $n);
        DB::table('agent_conversation_messages')->insert([
            'id' => $id, 'conversation_id' => $state->id, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id,
            'agent' => ConsoleAgent::class, 'role' => $role, 'content' => $role.' '.$n, 'attachments' => '[]',
            'steps' => (string) json_encode($steps), 'usage' => '[]', 'meta' => '[]', 'status' => 'completed',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function compaction(ConsoleConversation $state, ?string $through): Compaction
    {
        $compaction = new Compaction($state->compactions + 1, Compaction::TRIGGER_AUTO, $through, 1000, 4, 'Earlier work.', '2026-11-20T10:00:00+00:00');
        $state->forceFill([
            'compactions' => $compaction->id,
            'compaction_history' => [...($state->compaction_history ?? []), $compaction->toArray()],
        ])->save();

        return $compaction;
    }

    /**
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     * @return list<string>
     */
    private function ids(TestResponse $response, string $path): array
    {
        return array_values(array_map('strval', array_column((array) $response->json($path), 'id')));
    }
}
