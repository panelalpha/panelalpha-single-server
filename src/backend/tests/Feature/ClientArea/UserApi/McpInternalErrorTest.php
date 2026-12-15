<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\TaskListTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use RuntimeException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A fault of the panel itself while a tool runs (e.g. SQLite `database is
 * locked`) answers the JSON-RPC internal error (-32603) with the call's id, not
 * Laravel's bare 500 an MCP client cannot read; the fault is still logged.
 */
final class McpInternalErrorTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        app(McpToolCatalogue::class)->register(McpInternalErrorTestTool::class);
    }

    public function test_a_panel_fault_in_a_tool_answers_the_json_rpc_internal_error(): void
    {
        $owner = User::factory()->create();
        $key = (string) app(UserApiTokens::class)->create($owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => McpInternalErrorTestTool::NAME, 'arguments' => new \stdClass]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ]);

        $response->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 7)
            ->assertJsonPath('error.code', -32603)
            ->assertJsonPath('error.message', McpRouter::INTERNAL_ERROR_MESSAGE);
        $this->assertStringNotContainsString('database is locked', (string) $response->getContent());
    }
}

/**
 * Stands in for `task_list` and fails as the panel's database did.
 */
final class McpInternalErrorTestTool extends McpTool
{
    public const string NAME = 'task_list';

    public const string TOOLSET = TaskListTool::TOOLSET;

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return ['name' => self::NAME, 'description' => 'Fails.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass]];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        throw new RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked');
    }
}
