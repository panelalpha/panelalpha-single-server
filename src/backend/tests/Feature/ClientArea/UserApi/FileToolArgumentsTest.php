<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\FileManagerTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileUploadTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The MCP file tools on `<panel>/mcp`.
 *
 * - `file_upload` onto an existing name without `overwrite: true` is the tool's
 *   error, and an `overwrite` that is not a boolean is refused before anything
 *   is checked or written.
 * - `file_list` takes only a string `path` (the query string drops an empty list).
 */
final class FileToolArgumentsTest extends TestCase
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

    public function test_an_upload_onto_an_existing_name_without_overwrite_is_the_tools_error(): void
    {
        $this->fakeExistingFile();
        $key = $this->key();

        foreach ([[], ['overwrite' => false]] as $overwrite) {
            $result = $this->toolCall($key, 'file_upload', [
                'name' => 'site1',
                'path' => 'public_html',
                'uploads' => [['file' => 'ow.txt', 'content' => 'NEW']],
                ...$overwrite,
            ]);

            $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
            $this->assertStringContainsString(sprintf(FileUploadTool::NOT_UPLOADED_EXISTS, 'ow.txt'), $this->text($result));
        }

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/files/upload'));
    }

    public function test_an_upload_the_disk_quota_stops_part_way_is_the_tools_error_naming_the_files(): void
    {
        $uploads = 0;
        // Engine: core/app/System/Project/FileManager.php:267 -> a write the quota stops answers cat's error, home-relative
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:744 -> files/upload 400 {message} once the quota is full
            'engine.example.com/api/projects/site1/files/upload' => function () use (&$uploads) {
                return ++$uploads === 1 ? Http::response(['success' => true]) : Http::response(['message' => 'cat: /public_html/big.bin: Disk quota exceeded (exit code 1)'], 400);
            },
        ]);

        $result = $this->toolCall($this->key(), 'file_upload', [
            'name' => 'site1',
            'path' => 'public_html',
            'uploads' => [['file' => 'small.txt', 'content' => 'x'], ['file' => 'big.bin', 'content' => 'y']],
        ]);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString("Not uploaded: big.bin. The project's disk quota is full", $this->text($result));
    }

    public function test_an_overwrite_that_is_not_a_boolean_is_refused_before_anything_is_written(): void
    {
        $this->fakeExistingFile();
        $key = $this->key();

        foreach (['true', 'false', 1, 0] as $overwrite) {
            $result = $this->toolCall($key, 'file_upload', [
                'name' => 'site1',
                'path' => 'public_html',
                'uploads' => [['file' => 'ow.txt', 'content' => 'NEW']],
                'overwrite' => $overwrite,
            ]);

            $this->assertTrue($result['isError'] ?? null, (string) json_encode($overwrite));
            $this->assertStringContainsString(FileUploadTool::OVERWRITE_NOT_BOOLEAN, $this->text($result), (string) json_encode($overwrite));
        }

        Http::assertNothingSent();
    }

    public function test_an_upload_with_overwrite_true_still_writes_over_the_existing_file(): void
    {
        $this->fakeExistingFile();

        $result = $this->toolCall($this->key(), 'file_upload', [
            'name' => 'site1',
            'path' => 'public_html',
            'uploads' => [['file' => 'ow.txt', 'content' => 'NEW']],
            'overwrite' => true,
        ]);

        $this->assertFalse($result['isError'] ?? null, (string) json_encode($result));
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/files/upload'));
    }

    public function test_a_list_path_that_is_not_a_string_is_refused_instead_of_listing_the_home(): void
    {
        $this->fakeExistingFile();
        $key = $this->key();

        foreach ([new \stdClass, [], ['public_html'], 5] as $path) {
            $result = $this->toolCall($key, 'file_list', ['name' => 'site1', 'path' => $path]);

            $this->assertTrue($result['isError'] ?? null, (string) json_encode($path));
            $this->assertStringContainsString(FileManagerTool::PATH_NOT_STRING, $this->text($result), (string) json_encode($path));
        }

        Http::assertNothingSent();
    }

    /**
     * A `file_delete` call is told which paths were not there and which were deleted; the others in the list are
     * still deleted.
     *
     * @param  list<string>  $paths
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletesWithMissingPaths')]
    public function test_a_delete_naming_paths_that_are_not_there_is_the_tools_error_naming_them(array $paths, string $message): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:122-125 -> files/remove 404 `Invalid path` for a path that is not there
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:122-125 -> files/remove 404 `Invalid path`; :134-136 -> success
            'engine.example.com/api/projects/site1/files/remove' => fn (Request $request) => str_contains((string) $request['path'], 'nosuch') ? Http::response(['message' => 'Invalid path'], 404) : Http::response(['success' => true]),
        ]);

        $result = $this->toolCall($this->key(), 'file_delete', ['name' => 'site1', 'paths' => $paths, 'confirm' => true]);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString($message, $this->text($result));
        // Every path was tried: a missing one does not stop the others.
        $this->assertCount(count($paths), Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/files/remove')));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function deletesWithMissingPaths(): array
    {
        return [
            'a path that was never there' => [
                ['public_html/t/nosuch-file.txt'],
                'Not found, so not deleted: public_html/t/nosuch-file.txt. Nothing was deleted.',
            ],
            'a list where one path is missing' => [
                ['public_html/t/keep1.txt', 'public_html/t/nosuch-zzz.txt', 'public_html/t/keep2.txt'],
                'Not found, so not deleted: public_html/t/nosuch-zzz.txt. Deleted: public_html/t/keep1.txt, public_html/t/keep2.txt.',
            ],
        ];
    }

    /**
     * The Engine with `public_html/ow.txt` already there; every write accepted.
     */
    private function fakeExistingFile(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:442 -> files/mv
            'engine.example.com/api/projects/site1/files/mv' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:599 -> files/list, {data:[FileEntry], meta:{path,truncated,total}}
            'engine.example.com/api/projects/site1/files/list*' => Http::response(['data' => [], 'meta' => ['path' => '/', 'truncated' => false, 'total' => 0]]),
        ]);
    }

    private function key(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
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
