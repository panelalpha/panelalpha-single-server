<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\EnvFileMask;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The env values over `<panel>/mcp`. The browser gives the account's password
 * before it sees or changes a value (EnvFileHiddenValuesTest); an MCP key,
 * the one handed to an AI assistant, has no password to give, so it reads them
 * masked and changes none.
 *
 * Every value here is fake.
 */
final class McpEnvValuesTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const array VARS = [
        ['key' => 'APP_ENV', 'value' => 'production', 'masked' => false],
        ['key' => 'API_TOKEN', 'value' => 'fake-token-0003', 'masked' => false],
    ];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->owner = User::factory()->create();
        $this->syncedApplication($this->owner, 'site1', ['details' => ['template' => 'dind']]);
        $this->app['auth']->forgetGuards();
        Http::fake([
            'engine.example.com/api/projects/site1/env-vars*' => function (Request $request) {
                if ($request->method() === 'PUT') {
                    // Engine: core/app/Http/Controllers/User/EnvVarsController.php:122 -> EnvVarsController::update, {data:{keys}}
                    return Http::response(['data' => ['keys' => array_keys((array) $request['env_vars'])]]);
                }

                // Engine: core/app/Http/Controllers/User/EnvVarsController.php:49 -> EnvVarsController::index, EnvVarsResource {data:{vars,applied_keys}}
                return Http::response(['data' => ['vars' => self::VARS, 'applied_keys' => []]]);
            },
        ]);
    }

    public function test_env_file_get_answers_every_value_masked(): void
    {
        $result = $this->toolCall('env_file_get', ['name' => 'site1', 'path' => 'project/.env']);

        $this->assertNotTrue($result['isError'] ?? null, (string) json_encode($result));
        $data = (array) (json_decode($this->text($result), true)['data'] ?? []);
        $this->assertSame('APP_ENV='.EnvFileMask::MASK."\nAPI_TOKEN=".EnvFileMask::MASK."\n", $data['contents'] ?? null);
        $this->assertTrue($data['masked'] ?? null);
        $this->assertStringNotContainsString('fake-token-0003', $this->text($result));
    }

    public function test_env_file_set_is_refused_and_changes_nothing(): void
    {
        $result = $this->toolCall('env_file_set', ['name' => 'site1', 'path' => 'project/.env', 'mode' => 'raw', 'contents' => "API_TOKEN=changed\n", 'restart' => false]);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString(McpTool::ENV_VALUES_REFUSED, $this->text($result));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_env_var_set_is_refused_and_changes_nothing(): void
    {
        $result = $this->toolCall('env_var_set', ['name' => 'site1', 'env_vars' => ['API_TOKEN' => 'changed'], 'apply' => 'none']);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString(McpTool::ENV_VALUES_REFUSED, $this->text($result));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with a new MCP key of the owner.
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
