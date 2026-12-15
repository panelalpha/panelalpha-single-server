<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A delete of the home itself (`items:[{path:"."}]`) is refused, and a
 * multi-element zip the Engine refuses part of leaves no archive behind.
 */
class FileManagerFailureLeftoversTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    /**
     * @return array<string, array{list<array{path: string}>}>
     */
    public static function homeItself(): array
    {
        return [
            'dot' => [[['path' => '.']]],
            'dot slash' => [[['path' => './']]],
            'dot dot inside' => [[['path' => 'public_html/..']]],
            'with a real file' => [[['path' => 'public_html/a.txt'], ['path' => '.']]],
        ];
    }

    /**
     * @param  list<array{path: string}>  $items
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('homeItself')]
    public function test_a_delete_of_the_home_itself_is_refused_and_removes_nothing(array $items): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => $items])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'Cannot delete selected file(s).');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }

    public function test_a_multi_element_zip_that_fails_removes_the_archive_it_began(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :196 -> files/zip; :95 -> files/remove
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/zip' => Http::sequence()
                ->push(['success' => true])
                ->push(['message' => 'No file or folder at public_html/nope.txt.'], 400),
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:178
            ->postJson("/api/file-manager/zip/{$application->id}", [
                'path' => 'public_html',
                'name' => 'zpartial.zip',
                'elements' => ['directories' => [], 'files' => ['public_html/pfile.txt', 'public_html/nope.txt']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/files/remove')
            && ($request['path'] ?? null) === 'public_html/zpartial.zip');
    }

    /**
     * `zip` writes `name.zip` for a name without an extension, so the check and
     * the removal must use that name.
     */
    public function test_a_failed_zip_named_without_an_extension_removes_the_zip_archive_it_began(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :196 -> files/zip; :95 -> files/remove
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/zip' => Http::sequence()
                ->push(['success' => true])
                ->push(['message' => 'No file or folder at public_html/nope.txt.'], 400),
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:178
            ->postJson("/api/file-manager/zip/{$application->id}", [
                'path' => 'public_html',
                'name' => 'ck-z1000',
                'elements' => ['directories' => [], 'files' => ['public_html/pfile.txt', 'public_html/nope.txt']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/files/zip')
            && ($request['zip_path'] ?? null) === 'public_html/ck-z1000.zip');
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/files/remove')
            && ($request['path'] ?? null) === 'public_html/ck-z1000.zip');
    }

    public function test_a_failed_zip_into_an_existing_archive_leaves_that_archive(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :196 -> files/zip
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true, 'path' => 'public_html/old.zip']),
            'engine.example.com/api/projects/site1/files/zip' => Http::sequence()
                ->push(['success' => true])
                ->push(['message' => 'No file or folder at public_html/nope.txt.'], 400),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:178
            ->postJson("/api/file-manager/zip/{$application->id}", [
                'path' => 'public_html',
                'name' => 'old.zip',
                'elements' => ['directories' => [], 'files' => ['public_html/pfile.txt', 'public_html/nope.txt']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }
}
