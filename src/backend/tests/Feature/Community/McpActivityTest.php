<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Mcp\McpAlwaysAvailable;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use PanelAlpha\EngineClient\EngineConnection;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The panel's own MCP activity log: `<panel>/mcp` writes one row per
 * `tools/call` once the answer has streamed (the Engine's for an Engine
 * token, the panel's for a key), and `GET /api/mcp-tokens/activity` reads
 * it. MCP can be turned off: `/mcp` then
 * refuses every call before the Engine.
 */
class McpActivityTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    /** @var array{0: array<string, mixed>|string, 1: int, 2: array<string, string>} the Engine's MCP answer */
    private array $answer = [['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]]], 200, []];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        // Engine: core/app/Mcp/Servers/EngineServer.php:61 -> class EngineServer extends Server
        Http::fake(['engine.example.com/mcp' => fn () => Http::response(...$this->answer)]);
    }

    private function token(User $user, int $engineTokenId = 6, string $name = 'Claude'): McpToken
    {
        return McpToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => $name,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return TestResponse<Response>
     */
    private function mcp(int $engineTokenId, array $body): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        $response = $this->postJson('/mcp', $body, [
            'Authorization' => 'Bearer '.$engineTokenId.'|secret',
            'Accept' => 'application/json, text/event-stream',
        ]);
        if ($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            $response->streamedContent();
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function toolCall(string $tool, array $arguments = [], int $id = 1): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function activity(array $query = []): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:111 (new: the panel's own log)
        return $this->getJson('/api/mcp-tokens/activity'.($query === [] ? '' : '?'.http_build_query($query)));
    }

    private function row(User $user, McpToken $token, string $tool, string $type = ApiActivityLog::TOKEN_MCP): ApiActivityLog
    {
        return ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_MCP, 'token_type' => $type, 'token_id' => $token->id, 'token_name' => $token->name,
            'user_id' => $user->id, 'engine_id' => EngineConnection::DEFAULT_ID, 'action' => $tool, 'status' => 'success', 'duration_ms' => 3,
        ]);
    }

    public function test_a_tool_call_is_logged_with_its_project_and_nothing_else_it_was_given(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user);

        $this->mcp(6, self::toolCall('mysql_database_create', ['project' => 'site1', 'password' => 'hunter2', 'name' => 'db']))->assertOk();

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(ApiActivityLog::KIND_MCP, $row->kind);
        $this->assertSame(ApiActivityLog::TOKEN_MCP, $row->token_type);
        $this->assertSame($token->id, $row->token_id);
        $this->assertSame('Claude', $row->token_name);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(EngineConnection::DEFAULT_ID, $row->engine_id);
        $this->assertSame('site1', $row->project);
        $this->assertSame('mysql_database_create', $row->action);
        $this->assertSame('success', $row->status);
        $this->assertNull($row->error_message);
        $this->assertNull($row->method);
        $this->assertNull($row->path);
        $this->assertSame(TestNetwork::LOOPBACK, $row->ip);
        $this->assertGreaterThanOrEqual(0, $row->duration_ms);
        $this->assertStringNotContainsString('hunter2', (string) json_encode($row->getAttributes()));
        $this->assertStringNotContainsString('secret', (string) json_encode($row->getAttributes()));
    }

    public function test_a_username_argument_names_the_project(): void
    {
        $this->token(User::factory()->create());

        $this->mcp(6, self::toolCall('project_get', ['username' => 'site2']))->assertOk();

        $this->assertSame('site2', ApiActivityLog::query()->sole()->project);
    }

    public function test_other_json_rpc_methods_are_not_logged(): void
    {
        $this->token(User::factory()->create());

        $this->mcp(6, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []])->assertOk();
        $this->mcp(6, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertOk();

        $this->assertSame(0, ApiActivityLog::query()->count());
    }

    public function test_a_tool_result_with_is_error_is_an_error_with_its_message(): void
    {
        $this->token(User::factory()->create());
        $this->answer = [['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => str_repeat('x', 600)]]]], 200, []];

        $this->mcp(6, self::toolCall('project_delete', ['project' => 'site1']))->assertOk();

        $row = ApiActivityLog::query()->sole();
        $this->assertSame('error', $row->status);
        $this->assertSame(str_repeat('x', 500), $row->error_message);
    }

    public function test_a_failed_tool_result_without_a_text_is_an_error_without_a_message(): void
    {
        $this->token(User::factory()->create());
        // Engine: core/app/Mcp/Servers/EngineServer.php:61 -> a failed tool result holding only an image
        $this->answer = [['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true, 'content' => [['type' => 'image', 'data' => 'AAAA', 'mimeType' => 'image/png']]]], 200, []];

        $this->mcp(6, self::toolCall('project_screenshot', ['project' => 'site1']))->assertOk();

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(['error', null], [$row->status, $row->error_message]);
    }

    public function test_a_json_rpc_error_in_a_streamed_answer_is_an_error(): void
    {
        $this->token(User::factory()->create());
        $event = 'data: '.json_encode(['jsonrpc' => '2.0', 'id' => 7, 'error' => ['code' => -32602, 'message' => 'Unknown tool']]);
        $this->answer = ["event: message\n".$event."\n\n", 200, ['Content-Type' => 'text/event-stream']];

        $this->mcp(6, self::toolCall('nope', [], 7))->assertOk();

        $row = ApiActivityLog::query()->sole();
        $this->assertSame('error', $row->status);
        $this->assertSame('Unknown tool', $row->error_message);
    }

    public function test_an_answer_that_names_no_call_is_judged_by_its_status(): void
    {
        $this->token(User::factory()->create());
        $this->answer = [['message' => 'Unauthenticated.'], 401, []];

        $this->mcp(6, self::toolCall('project_get'))->assertUnauthorized();

        $this->assertSame('error', ApiActivityLog::query()->sole()->status);
    }

    public function test_every_call_of_a_batch_gets_its_own_row_and_outcome(): void
    {
        $this->token(User::factory()->create());
        $this->answer = [[
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => []]],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'No such project.']]]],
        ], 200, []];

        $this->mcp(6, [self::toolCall('project_get', ['project' => 'a'], 1), self::toolCall('project_get', ['project' => 'b'], 2), ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']])->assertOk();

        $this->assertSame([['a', 'success', null], ['b', 'error', 'No such project.']], ApiActivityLog::query()->orderBy('id')->get()
            ->map(static fn (ApiActivityLog $row): array => [$row->project, $row->status, $row->error_message])->all());
    }

    public function test_a_tool_call_is_answered_when_its_row_cannot_be_written(): void
    {
        Exceptions::fake();
        $this->token(User::factory()->create());
        ApiActivityLog::creating(static function (): void {
            throw new \RuntimeException('The log is full.');
        });

        $response = $this->mcp(6, self::toolCall('project_get', ['project' => 'site1']));

        $response->assertOk();
        $this->assertStringContainsString('"ok"', (string) ($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent()));
        Exceptions::assertReported(static fn (\RuntimeException $e): bool => $e->getMessage() === 'The log is full.');
        $this->assertSame(0, ApiActivityLog::query()->count());
    }

    public function test_a_tool_name_and_a_project_are_cut_to_their_columns(): void
    {
        $this->token(User::factory()->create());

        $this->mcp(6, self::toolCall(str_repeat('t', 300), ['project' => str_repeat('p', 300)]))->assertOk();

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(str_repeat('t', 255), $row->action);
        $this->assertSame(str_repeat('p', 255), $row->project);
    }

    public function test_a_call_the_panel_refuses_is_not_logged(): void
    {
        $this->mcp(6, self::toolCall('project_get'))->assertUnauthorized();

        $this->assertSame(0, ApiActivityLog::query()->count());
        Http::assertNothingSent();
    }

    public function test_mcp_turned_off_refuses_a_token_without_calling_the_engine(): void
    {
        $this->token(User::factory()->create());
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $response = $this->mcp(6, self::toolCall('project_get'));

        $response->assertForbidden();
        // The refusal answers the request's id.
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32001, 'message' => 'MCP is turned off in Settings.']], $response->json());
        $this->getJson('/mcp/check', ['Authorization' => 'Bearer 6|secret'])->assertForbidden();
        $this->assertSame(0, ApiActivityLog::query()->count());
        Http::assertNothingSent();
    }

    public function test_an_edition_without_the_switch_keeps_mcp_on(): void
    {
        $this->token(User::factory()->create());
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);
        $this->app->bind(McpAvailability::class, McpAlwaysAvailable::class);

        $this->mcp(6, self::toolCall('project_get'))->assertOk();

        Http::assertSentCount(1);
    }

    public function test_the_activity_lists_the_users_calls_newest_first_with_the_listed_token_id(): void
    {
        $user = User::factory()->create();
        $first = $this->token($user, 6, 'Claude');
        $second = $this->token($user, 9, 'Cursor');
        $this->row($user, $first, 'project_get');
        $this->row($user, $second, 'project_delete', ApiActivityLog::TOKEN_OAUTH);
        $other = User::factory()->create();
        $this->row($other, $this->token($other, 12), 'system_info');
        $this->actingAs($user);

        $response = $this->activity()->assertOk();

        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 10, 'total' => 2], $response->json('meta'));
        $rows = (array) $response->json('data');
        $this->assertSame(['project_delete', 'project_get'], array_column($rows, 'tool'));
        $this->assertSame([9, 6], array_column($rows, 'token_id'));
        $this->assertSame(['id', 'token_id', 'token_type', 'token_name', 'engine_id', 'project', 'tool', 'status', 'error_message', 'duration_ms', 'created_at'], array_keys($rows[0]));
        $this->assertSame([ApiActivityLog::TOKEN_OAUTH, 'Cursor', EngineConnection::DEFAULT_ID, 'success', 3], [$rows[0]['token_type'], $rows[0]['token_name'], $rows[0]['engine_id'], $rows[0]['status'], $rows[0]['duration_ms']]);
        $this->assertIsString($rows[0]['created_at']);
    }

    public function test_the_activity_is_filtered_by_listed_token_ids_and_type_and_ignores_foreign_ids(): void
    {
        $user = User::factory()->create();
        $first = $this->token($user, 6);
        $second = $this->token($user, 9);
        $this->row($user, $first, 'project_get');
        $this->row($user, $second, 'project_delete', ApiActivityLog::TOKEN_OAUTH);
        $other = User::factory()->create();
        $this->row($other, $this->token($other, 12), 'system_info');
        $first->delete();
        $this->actingAs($user);

        $this->assertSame(['project_get'], array_column((array) $this->activity(['token_ids' => [6]])->assertOk()->json('data'), 'tool'));
        $this->assertSame(['project_delete', 'project_get'], array_column((array) $this->activity(['token_ids' => [6, 9, 12]])->json('data'), 'tool'));
        $this->assertSame([], $this->activity(['token_ids' => [12, 99]])->json('data'));
        $this->assertSame(['project_delete'], array_column((array) $this->activity(['token_type' => ApiActivityLog::TOKEN_OAUTH])->json('data'), 'tool'));
        $this->activity(['token_ids' => ['x']])->assertStatus(422);
        $this->activity(['token_type' => 'rest_token'])->assertStatus(422);
    }

    public function test_a_key_made_on_the_connect_ai_page_calls_the_panels_tools_and_its_calls_are_listed(): void
    {
        $user = User::factory()->create();
        $legacy = $this->token($user, 6);
        $this->row($user, $legacy, 'project_get');
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $made = $this->actingAs($user)->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        $called = $this->postJson('/mcp', self::toolCall('label_list'), [
            // CA reads: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
            'Authorization' => 'Bearer '.$made->json('data.plain_text_token'),
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        if ($called->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            $called->streamedContent();
        }
        // The panel answers its own tool: the Engine's MCP server is never called.
        Http::assertNotSent(static fn ($request): bool => str_ends_with($request->url(), '/mcp'));
        $this->actingAs($user);

        $rows = (array) $this->activity()->assertOk()->json('data');
        $this->assertSame([['label_list', ApiActivityLog::TOKEN_USER, $made->json('data.id')], ['project_get', ApiActivityLog::TOKEN_MCP, 6]], array_map(static fn (array $row): array => [$row['tool'], $row['token_type'], $row['token_id']], $rows));
        // A key is named by its id alone; an Engine token by its id on its Engine.
        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_ids' => [$made->json('data.id')]])->json('data'), 'tool'));
        $this->assertSame(['project_get'], array_column((array) $this->activity(['token_ids' => [6], 'engine_id' => EngineConnection::DEFAULT_ID])->json('data'), 'tool'));
        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_type' => ApiActivityLog::TOKEN_USER])->json('data'), 'tool'));
    }

    public function test_a_deleted_keys_calls_stay_in_the_activity(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $id = (int) $this->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertCreated()->json('data.id');
        ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => $id, 'token_name' => 'Codex',
            'user_id' => $user->id, 'engine_id' => EngineConnection::DEFAULT_ID, 'action' => 'label_list', 'status' => 'success', 'duration_ms' => 3,
        ]);
        // A key is deleted outright (no soft delete), unlike an Engine token's row.
        UserApiToken::query()->whereKey($id)->delete();

        // `/user-api/activity` keeps such a call, as it keeps a deleted Engine token's calls; so does this list.
        $rows = (array) $this->activity()->assertOk()->json('data');
        $this->assertSame([['label_list', ApiActivityLog::TOKEN_USER, 'Codex']], array_map(static fn (array $row): array => [$row['tool'], $row['token_type'], $row['token_name']], $rows));
        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_type' => ApiActivityLog::TOKEN_USER])->json('data'), 'tool'));
    }

    public function test_the_activity_filtered_by_a_deleted_key_lists_its_calls(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77
        $id = (int) $this->postJson('/api/mcp-tokens', ['name' => 'Codex'])->assertCreated()->json('data.id');
        ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => $id, 'token_name' => 'Codex',
            'user_id' => $user->id, 'engine_id' => EngineConnection::DEFAULT_ID, 'action' => 'label_list', 'status' => 'success', 'duration_ms' => 3,
        ]);
        $other = User::factory()->create();
        ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => $id + 1, 'token_name' => 'Foreign',
            'user_id' => $other->id, 'engine_id' => EngineConnection::DEFAULT_ID, 'action' => 'system_info', 'status' => 'success', 'duration_ms' => 3,
        ]);
        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_ids' => [$id]])->assertOk()->json('data'), 'tool'));

        UserApiToken::query()->whereKey($id)->delete();

        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_ids' => [$id]])->assertOk()->json('data'), 'tool'));
        $this->assertSame(['label_list'], array_column((array) $this->activity(['token_ids' => [$id, $id + 1]])->json('data'), 'tool'));
    }

    public function test_the_activity_is_paged_by_ten(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user);
        foreach (range(1, 25) as $i) {
            $this->row($user, $token, 'tool_'.$i);
        }
        $this->actingAs($user);

        $second = $this->activity(['page' => 2])->assertOk();

        $this->assertSame(['current_page' => 2, 'last_page' => 3, 'per_page' => 10, 'total' => 25], $second->json('meta'));
        $this->assertSame(['tool_15', 'tool_14', 'tool_13', 'tool_12', 'tool_11', 'tool_10', 'tool_9', 'tool_8', 'tool_7', 'tool_6'], array_column((array) $second->json('data'), 'tool'));
        $this->assertSame('tool_25', $this->activity()->json('data.0.tool'));
    }

    public function test_the_activity_needs_a_signed_in_user(): void
    {
        $this->activity()->assertUnauthorized();
    }
}
