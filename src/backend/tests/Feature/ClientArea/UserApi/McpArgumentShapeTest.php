<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The panel MCP's arguments are checked before a tool runs:
 *
 * - a route tool's arguments are held to its schema (`file_write` `content`,
 *   `domain_php_directives_set` `settings`);
 * - a setting `key` is bounded below the Engine's URL limit;
 * - `file_delete` with `paths` that is not a list names `paths`;
 * - a `deploy_log_live` `offset` that is no integer of 0 or more is refused;
 * - a `page: {}` is refused (an empty `arguments: []` stays no arguments, as
 *   `{}`: PHP clients send it; a non-empty list is refused);
 * - an `execute_tools` call without `name` is refused;
 * - `execute_tools` answers every call, also those after a failing one.
 *
 * Every refusal here is made before anything reaches the Engine.
 */
final class McpArgumentShapeTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_file_write_with_content_that_is_not_text_is_refused_and_writes_nothing(): void
    {
        $key = $this->key();

        foreach ([['keep' => 'THIS'], ['SECRET'], true, false] as $content) {
            $result = $this->toolCall($key, 'file_write', ['name' => 'site1', 'path' => 'public_html', 'file' => 'keep.txt', 'content' => $content]);

            $this->assertTrue($result['isError'] ?? null, (string) json_encode($content));
            $this->assertStringContainsString('`content` must be a string.', $this->text($result), (string) json_encode($content));
        }

        // Left out or null, it is refused too, instead of writing an empty file.
        $result = $this->toolCall($key, 'file_write', ['name' => 'site1', 'path' => 'public_html', 'file' => 'keep.txt']);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('Pass `content` to call file_write.', $this->text($result));
        $result = $this->toolCall($key, 'file_write', ['name' => 'site1', 'path' => 'public_html', 'file' => 'keep.txt', 'content' => null]);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('Pass `content` to call file_write.', $this->text($result));

        Http::assertNothingSent();
    }

    public function test_php_directives_that_are_not_a_list_are_refused(): void
    {
        $result = $this->toolCall($this->key(), 'domain_php_directives_set', ['name' => 'site1', 'domain' => 'site1.example.com', 'settings' => 'str']);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('`settings` must be a list.', $this->text($result));
        Http::assertNothingSent();
    }

    public function test_a_log_offset_that_is_no_whole_number_of_0_or_more_is_refused(): void
    {
        $key = $this->key();

        foreach (['x' => 'an integer', '1.5' => 'an integer', '-5' => 'at least 0'] as $offset => $wanted) {
            foreach ([(string) $offset, json_decode((string) $offset)] as $sent) {
                if ($sent === null) {
                    continue;
                }
                $result = $this->toolCall($key, 'deploy_log_live', ['name' => 'site1', 'offset' => $sent]);
                $this->assertTrue($result['isError'] ?? null, (string) json_encode($sent));
                $this->assertStringContainsString('`offset` must be '.$wanted.'.', $this->text($result), (string) json_encode($sent));
            }
        }
        Http::assertNothingSent();

        foreach ([['offset' => 0], ['offset' => '3'], []] as $arguments) {
            $result = $this->toolCall($key, 'deploy_log_live', ['name' => 'site1'] + $arguments);
            $this->assertNotTrue($result['isError'] ?? false, (string) json_encode([$arguments, $result]));
        }
    }

    public function test_file_delete_names_its_own_argument(): void
    {
        $key = $this->key();

        $result = $this->toolCall($key, 'file_delete', ['name' => 'site1', 'paths' => 'public_html/a.txt']);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('`paths` must be a list.', $this->text($result));

        $result = $this->toolCall($key, 'file_delete', ['name' => 'site1', 'paths' => []]);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('`paths` must hold at least 1 item.', $this->text($result));

        Http::assertNothingSent();
    }

    public function test_a_setting_key_longer_than_any_setting_is_refused_before_the_engine(): void
    {
        $result = $this->toolCall($this->key(), 'project_setting_set', ['name' => 'site1', 'key' => str_repeat('k', 10000), 'value' => 'v']);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('`key` must be at most 255 characters.', $this->text($result));
        Http::assertNothingSent();
    }

    public function test_arguments_sent_as_a_list_and_a_page_that_is_not_a_number_are_refused(): void
    {
        $key = $this->key();

        // A list of values is not arguments.
        $answer = $this->rpc($key, ['name' => 'project_list', 'arguments' => ['site1']]);
        $this->assertSame(-32602, $answer['error']['code'] ?? null, (string) json_encode($answer));
        $this->assertSame('Invalid params: `arguments` must be an object.', $answer['error']['message'] ?? null);

        // `{}` is still no arguments at all, and so is an empty `[]` (PHP's json_encode() of an empty map).
        $answer = $this->rpc($key, ['name' => 'file_delete', 'arguments' => new \stdClass]);
        $this->assertArrayNotHasKey('error', $answer, (string) json_encode($answer));
        $answer = $this->rpc($key, ['name' => 'file_delete', 'arguments' => []]);
        $this->assertArrayNotHasKey('error', $answer, (string) json_encode($answer));

        $result = $this->toolCall($key, 'project_list', ['page' => new \stdClass]);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('`page` must be an integer.', $this->text($result));

        Http::assertNothingSent();
    }

    public function test_an_execute_tools_call_without_a_name_is_refused_by_its_position(): void
    {
        $result = $this->toolCall($this->key(), 'execute_tools', ['calls' => [['tool' => 'file_list', 'arguments' => ['name' => 'site1']]]]);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('Call 1 names no tool: pass it as `name`, not `tool`.', (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        Http::assertNothingSent();
    }

    public function test_execute_tools_answers_every_call_and_names_the_ones_it_did_not_run(): void
    {
        $result = $this->toolCall($this->key(), 'execute_tools', ['calls' => [
            ['name' => 'file_delete', 'arguments' => ['name' => 'site1', 'paths' => 'public_html/a.txt']],
            ['name' => 'file_list', 'arguments' => ['name' => 'site1']],
            ['name' => 'file_list', 'arguments' => ['name' => 'site1', 'path' => 'public_html']],
        ]]);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $answer = json_decode($this->text($result), true);
        $this->assertFalse($answer['ok'] ?? null, $this->text($result));
        $this->assertCount(3, $answer['results'] ?? [], $this->text($result));
        $this->assertSame(['file_delete', 'file_list', 'file_list'], array_column($answer['results'], 'name'));
        foreach ([1, 2] as $index) {
            $this->assertTrue($answer['results'][$index]['isError'] ?? null);
            $this->assertSame('Not run: call 1 (file_delete) failed first.', $answer['results'][$index]['content'][0]['text'] ?? null);
        }

        // The calls after the failure did not run.
        Http::assertNothingSent();
    }

    private function key(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
    }

    /**
     * One JSON-RPC `tools/call` on `<panel>/mcp`, the whole answer.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $key, array $params): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ]);
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) json_decode((string) end($lines), true);
    }

    /**
     * The result of one `tools/call`.
     *
     * @param  array<string, mixed>|\stdClass  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array|\stdClass $arguments): array
    {
        return (array) ($this->rpc($key, ['name' => $tool, 'arguments' => $arguments])['result'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
