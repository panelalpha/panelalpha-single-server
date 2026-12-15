<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\EngineMcpCalls;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\TaskListTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `task_list` filters are bounded below the Engine's URL limit, and an Engine
 * 4xx is a refusal with its sentence; an Engine 5xx is still the outage.
 */
final class TaskListFilterLengthTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        app(McpToolCatalogue::class)->register(TaskListTool::class);
    }

    public function test_a_huge_since_is_a_field_error_without_an_engine_call(): void
    {
        Http::fake();

        $result = $this->toolCall('task_list', ['name' => 'site1', 'since' => str_repeat('A', 10000)]);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertStringContainsString('`since` must be at most', $this->text($result));
        Http::assertNothingSent();
    }

    public function test_an_engine_refusal_is_not_an_outage(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:107 -> index (nginx: 414 URI Too Long)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['message' => 'Request-URI Too Long'], 414)]);

        $result = $this->toolCall('task_list', ['name' => 'site1', 'since' => '2026-12-10T00:00:00Z']);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertNotSame(EngineMcpCalls::UNREACHABLE, $this->text($result));
    }

    public function test_an_engine_fault_is_still_the_outage(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:107 -> index
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['message' => 'Server Error'], 500)]);

        $result = $this->toolCall('task_list', ['name' => 'site1']);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertSame(EngineMcpCalls::UNREACHABLE, $this->text($result));
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with an MCP key of the owner.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $tool, array $arguments): array
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
