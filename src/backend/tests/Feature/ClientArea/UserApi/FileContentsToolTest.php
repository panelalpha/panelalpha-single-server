<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\FileManagerService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\FileContentsTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

final class FileContentsToolTest extends TestCase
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
    }

    public function test_a_file_over_the_cap_is_refused_with_the_way_to_read_it_in_pieces(): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:772 -> files/download
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => static fn (HttpRequest $request) => Http::response(
            str_repeat('A', str_contains($request->url(), 'big.txt') ? FileContentsTool::MAX_BYTES + 1 : FileContentsTool::MAX_BYTES),
        )]);

        $big = $this->toolCall('file_contents', ['name' => 'site1', 'path' => 'big.txt']);
        $this->assertTrue($big['isError'] ?? false);
        $this->assertSame(sprintf(FileContentsTool::TOO_LARGE, FileContentsTool::MAX_BYTES + 1, FileContentsTool::MAX_BYTES), $this->text($big));
        $this->assertLessThan(1024, strlen($this->text($big)));

        // A file of exactly the cap is answered whole.
        $fits = $this->toolCall('file_contents', ['name' => 'site1', 'path' => 'fits.txt']);
        $this->assertFalse($fits['isError'] ?? false);
        $this->assertStringContainsString(str_repeat('A', 64), $this->text($fits));
    }

    public function test_a_missing_file_a_folder_and_an_unreadable_path_are_told_apart(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:785-788 -> files/download, 404 "Invalid path" for all three
            'engine.example.com/api/projects/site1/files/download*' => Http::response(['message' => 'Invalid path'], 404),
            // Engine: core/app/Http/Controllers/User/FileController.php:595 -> files/stat
            'engine.example.com/api/projects/site1/files/stat*' => static fn (HttpRequest $request) => match (true) {
                str_contains($request->url(), 'nope.txt') => Http::response(['message' => 'Invalid path'], 404),
                // Engine: core/app/Http/Controllers/User/FileController.php:622-624 -> files/stat, {data: the entry}
                str_contains($request->url(), 'public_html') => Http::response(['data' => ['name' => 'public_html', 'type' => 'dir']]),
                // Engine: core/app/Http/Controllers/User/FileController.php:622-624 -> files/stat, {data: the entry}
                default => Http::response(['data' => ['name' => 'fifo', 'type' => 'other']]),
            },
        ]);

        foreach ([
            'nope.txt' => sprintf(FileManagerService::TEXT_NO_SUCH_FILE, 'nope.txt'),
            'public_html' => sprintf(FileManagerService::TEXT_IS_DIRECTORY, 'public_html'),
            'fifo' => sprintf(FileManagerService::TEXT_NOT_READABLE, 'fifo'),
        ] as $path => $message) {
            $result = $this->toolCall('file_contents', ['name' => 'site1', 'path' => $path]);
            $this->assertTrue($result['isError'] ?? false, $path);
            $this->assertSame($message, $this->text($result), $path);
        }
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with an MCP key of the owner.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $tool, array $arguments): array
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), null, null)['plain_text_token'];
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
