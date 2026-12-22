<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\FileManagerService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\FileFetchTool;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\FileMoveContentsTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A save checks that its file is still the one that was opened, then writes it. No other write of that file, on any
 * route, gets in between: it waits for its turn, or is refused when the turn does not come.
 */
class FileManagerSaveInTurnTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const int OPENED = 1_700_000_000;

    private User $user;

    private Application $application;

    /** What `files/stat` answers. */
    private int $mtime = self::OPENED;

    /** @var (\Closure(): void)|null what another request does right after the save's check */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->application = $this->syncedApplication($this->user);
        config(['client-area.file_manager_name_wait_seconds' => 0, 'client-area.file_manager_tree_wait_seconds' => 0]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:540 -> files/stat
            'engine.example.com/api/projects/site1/files/stat*' => function () {
                $answer = Http::response(['data' => ['type' => 'file', 'mtime' => $this->mtime]]);
                $meanwhile = $this->meanwhile;
                $this->meanwhile = null;
                if ($meanwhile !== null) {
                    $meanwhile();
                }

                return $answer;
            },
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => function () {
                $this->mtime = time();

                // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload
                return Http::response(['success' => true]);
            },
            // Engine: core/app/Http/Controllers/User/FileController.php:390 -> files/fetch; :332 -> files/move-contents
            'engine.example.com/api/projects/site1/files/fetch' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/move-contents' => Http::response(['success' => true]),
        ]);
    }

    public function test_a_second_save_of_the_same_opened_version_does_not_pass_the_check_of_the_first(): void
    {
        $second = null;
        $this->meanwhile = function () use (&$second): void {
            $second = $this->save(self::OPENED);
        };

        $first = $this->save(self::OPENED);

        $this->assertSame('success', $first['result']['status'] ?? null);
        $this->assertSame('error', $second['result']['status'] ?? null);
        $this->assertWrites(1, 'upload');

        // The next one in turn finds the file changed.
        $this->assertSame(FileManagerService::TEXT_FILE_CHANGED, $this->save(self::OPENED)['result']['message'] ?? null);
        $this->assertWrites(1, 'upload');
    }

    public function test_a_save_in_the_second_its_file_was_last_changed_still_moves_its_time_on(): void
    {
        $opened = $this->mtime = time();

        $this->assertSame('success', $this->save($opened)['result']['status'] ?? null);

        $this->assertGreaterThan($opened, $this->mtime);
        $this->assertSame(FileManagerService::TEXT_FILE_CHANGED, $this->save($opened)['result']['message'] ?? null);
    }

    public function test_an_overwriting_upload_does_not_land_between_the_check_and_the_write(): void
    {
        $upload = null;
        $this->meanwhile = function () use (&$upload): void {
            $upload = app(FileManagerService::class)->upload($this->application, 'public_html', [['stream' => 'UPLOADED', 'name' => 'a.txt']], true);
        };

        $this->assertSame('success', $this->save(self::OPENED)['result']['status'] ?? null);

        $this->assertSame('error', $upload['result']['status'] ?? null);
        $this->assertSame('Not uploaded: a.txt. Another change to a file of that name is still running: try again in a moment.', $upload['result']['message'] ?? null);
        $this->assertWrites(1, 'upload');
    }

    public function test_a_fetch_or_a_move_of_a_folders_contents_does_not_land_between_them_either(): void
    {
        $refused = [];
        $this->meanwhile = function () use (&$refused): void {
            $refused[] = $this->refusalOf(FileFetchTool::class, ['url' => 'https://example.com/a.txt', 'path' => '/public_html', 'overwrite' => true]);
            $refused[] = $this->refusalOf(FileMoveContentsTool::class, ['source_path' => 'incoming', 'dest_path' => 'public_html']);
        };

        $this->assertSame('success', $this->save(self::OPENED)['result']['status'] ?? null);

        $this->assertSame([409, 409], $refused);
        $this->assertWrites(0, 'fetch');
        $this->assertWrites(0, 'move-contents');
    }

    public function test_a_save_waits_for_a_write_that_is_running(): void
    {
        config(['client-area.file_manager_name_wait_seconds' => 5]);
        Cache::lock('file-manager:rename:'.$this->application->id.':'.sha1('public_html/a.txt'), 1)->get();

        $this->assertSame('success', $this->save(self::OPENED)['result']['status'] ?? null);
    }

    public function test_the_locks_are_free_again_after_a_refused_save(): void
    {
        $this->mtime = self::OPENED + 5;

        $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:151
            ->call('POST', "/api/file-manager/update-file/{$this->application->id}", [
                'path' => 'public_html', 'name' => 'a.txt', 'mtime' => (string) self::OPENED,
            ], [], ['file' => UploadedFile::fake()->createWithContent('a.txt', 'MINE')], ['HTTP_ACCEPT' => 'application/json'])
            ->assertConflict();

        $this->assertSame('success', $this->save(self::OPENED + 5)['result']['status'] ?? null);
    }

    /** @return array<string, mixed> */
    private function save(int $mtime): array
    {
        return app(FileManagerService::class)->updateFile($this->application, 'public_html', 'MINE', 'a.txt', 4, true, $mtime);
    }

    /**
     * @param  class-string<FileFetchTool|FileMoveContentsTool>  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function refusalOf(string $tool, array $arguments): ?int
    {
        try {
            app($tool)->answer(new McpToolCall($this->user, null, ['name' => 'site1', ...$arguments], $this->application));
        } catch (UserApiRefusal $e) {
            return $e->status;
        }

        return null;
    }

    private function assertWrites(int $times, string $route): void
    {
        $this->assertCount($times, Http::recorded(static fn ($request): bool => str_ends_with($request->url(), '/files/'.$route)), $route);
    }
}
