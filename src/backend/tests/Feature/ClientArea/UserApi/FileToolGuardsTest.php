<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\SshRunTool;
use PanelAlpha\ClientArea\UserApi\Tools\FilePasteTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The file and shell tools refuse what would take a site down, replace a file unasked or be cut off half-way. The File
 * Manager's Permissions and Upload from URL dialogs call the tools' own routes, so one refusal holds everywhere.
 */
final class FileToolGuardsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->user = User::factory()->create();
        $this->application = $this->syncedApplication($this->user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:60 -> index, `details.document_root` from the home
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['domain' => 'shop.example.org', 'type' => 'main', 'details' => ['document_root' => '/shop.example.org/public_html']],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => static fn (Request $request) => Http::response([
                'exists' => ($request->data()['path'] ?? null) === 'shop.example.org/public_html/taken.txt',
            ]),
            // Engine: core/app/Http/Controllers/User/FileController.php:441 -> files/chmod; :390 -> files/fetch
            'engine.example.com/api/projects/site1/files/chmod' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/fetch' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/SshController.php:47 -> run(), {exit_code, stdout, stderr}
            'engine.example.com/api/projects/site1/ssh/command' => Http::response(['exit_code' => 0, 'stdout' => '', 'stderr' => '']),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function closingModes(): array
    {
        return [
            'the document root' => ['shop.example.org/public_html', '000'],
            'the domain folder above it' => ['/shop.example.org/', '0000'],
            'its absolute path' => ['/home/site1/shop.example.org/public_html', '000'],
            'its old absolute path' => ['/var/www/shop.example.org/public_html', '000'],
            'a path with dots' => ['shop.example.org/./x/../public_html', '000'],
            'closed to the web server only' => ['shop.example.org/public_html', '750'],
            'closed to PHP only' => ['shop.example.org/public_html', '0655'],
            'not enterable at all' => ['shop.example.org/public_html', '644'],
        ];
    }

    #[DataProvider('closingModes')]
    public function test_a_mode_that_closes_a_served_folder_to_the_site_is_refused(string $path, string $mode): void
    {
        $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:312
            ->putJson("/api/projects/{$this->application->id}/files/chmod", ['path' => $path, 'mode' => $mode])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/modals/FmPermissionsModal.vue:119
            ->assertJsonPath('message', trim((string) preg_replace('#^/(home/site1|var/www)?/?|/$|\./x/\.\./#', '', $path))
                ." holds the files a domain of this project serves, and mode {$mode} would take the site down, so nothing was changed. Use a mode that keeps the folder open to the site, such as 755 or 711.");

        $this->assertNotSentTo('files/chmod');
    }

    /** @return array<string, array{string, string}> */
    public static function harmlessModes(): array
    {
        return [
            'the usual mode' => ['shop.example.org/public_html', '0755'],
            'no listing' => ['shop.example.org/public_html', '711'],
            'set-group-ID' => ['shop.example.org', '2755'],
            'a folder inside the document root' => ['shop.example.org/public_html/private', '000'],
            'a folder beside it' => ['shop.example.org/public_html2', '700'],
        ];
    }

    #[DataProvider('harmlessModes')]
    public function test_a_mode_that_leaves_the_site_up_is_set(string $path, string $mode): void
    {
        $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:312
            ->putJson("/api/projects/{$this->application->id}/files/chmod", ['path' => $path, 'mode' => $mode])
            ->assertOk();

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/files/chmod') && $request->data() === ['path' => $path, 'mode' => $mode]);
    }

    public function test_a_fetch_onto_an_existing_name_is_refused(): void
    {
        foreach ([['filename' => 'taken.txt', 'url' => 'https://example.com/'], ['url' => 'https://example.com/files/taken.txt?v=2']] as $named) {
            $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:324
                ->postJson("/api/projects/{$this->application->id}/files/fetch", ['path' => '/shop.example.org/public_html', ...$named])
                ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/modals/FmFetchUrlModal.vue:138
                ->assertJsonPath('message', 'A file or folder named taken.txt is already in this folder, so nothing was downloaded. Choose another file name, or delete it first.');
        }

        $this->assertNotSentTo('files/fetch');
    }

    public function test_a_fetch_onto_a_free_name_or_with_overwrite_runs(): void
    {
        $body = ['url' => 'https://example.com/', 'path' => 'shop.example.org/public_html'];
        foreach ([['filename' => 'new.txt'], ['filename' => 'taken.txt', 'overwrite' => true]] as $named) {
            $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:324
                ->postJson("/api/projects/{$this->application->id}/files/fetch", [...$body, ...$named])
                ->assertOk();

            // `overwrite` is the panel's own argument.
            Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/files/fetch')
                && $request->data() == [...$body, 'filename' => $named['filename']]);
        }
    }

    public function test_a_command_longer_than_a_call_can_wait_is_refused_and_not_run(): void
    {
        foreach ([41, 900, 0] as $timeout) {
            $this->assertSame(422, $this->refusalOf(SshRunTool::class, ['command' => 'sleep 44', 'timeout' => $timeout])?->status, (string) $timeout);
        }

        $this->assertNotSentTo('ssh/command');
    }

    public function test_a_command_is_given_a_time_that_ends_inside_the_call(): void
    {
        app(SshRunTool::class)->answer($this->toolCall(['command' => 'ls']));
        app(SshRunTool::class)->answer($this->toolCall(['command' => 'ls', 'timeout' => 10]));

        $timeouts = array_map(static fn (array $pair): mixed => $pair[0]->data()['timeout'] ?? null, Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/ssh/command'))->all());
        $this->assertSame([40, 10], array_values($timeouts));
        // The Engine kills a command that ignores SIGTERM five seconds later; the answer has to arrive before the panel stops waiting.
        $this->assertGreaterThan(40 + 5, SshRunTool::ENGINE_TIMEOUT_SECONDS);
        $this->assertLessThan(60, SshRunTool::ENGINE_TIMEOUT_SECONDS);
    }

    public function test_a_paste_mode_the_tool_does_not_know_is_refused(): void
    {
        foreach (['cut', 'COPY', '', 1] as $mode) {
            $refusal = $this->refusalOf(FilePasteTool::class, ['path' => 'backup', 'mode' => $mode, 'files' => ['shop.example.org/public_html/a.txt']]);

            $this->assertSame(422, $refusal?->status, (string) json_encode($mode));
            $this->assertStringContainsString('`mode` must be one of: copy, move.', (string) $refusal?->getMessage());
        }

        $this->assertNotSentTo('files/cp');
        $this->assertNotSentTo('files/mv');
    }

    public function test_more_files_than_php_takes_at_once_are_refused_with_the_limit(): void
    {
        $limit = (int) ini_get('max_file_uploads');
        $names = array_map(static fn (int $n): string => "f{$n}.txt", range(1, $limit + 1));
        // PHP drops the files past its limit; the names all arrive.
        $files = array_map(static fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, 'x'), array_slice($names, 0, $limit));

        $this->actingAs($this->user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:139
            ->call('POST', "/api/file-manager/upload/{$this->application->id}", ['path' => 'shop.example.org', 'names' => $names], [], ['files' => $files], ['HTTP_ACCEPT' => 'application/json'])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:53
            ->assertJsonPath('errors.files.0', "At most {$limit} files can be uploaded at once and you sent ".($limit + 1).', so nothing was uploaded. Upload them in smaller groups.');

        $this->assertNotSentTo('files/upload');
    }

    /** @param  array<string, mixed>  $arguments */
    private function toolCall(array $arguments): McpToolCall
    {
        return new McpToolCall($this->user, null, ['name' => 'site1', ...$arguments], $this->application);
    }

    /**
     * @param  class-string<McpTool>  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function refusalOf(string $tool, array $arguments): ?UserApiRefusal
    {
        try {
            app($tool)->answer($this->toolCall($arguments));
        } catch (UserApiRefusal $e) {
            return $e;
        }

        return null;
    }

    private function assertNotSentTo(string $route): void
    {
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/'.$route));
    }
}
