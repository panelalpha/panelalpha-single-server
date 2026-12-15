<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A name is locked from the existence check until the write (the lock a rename
 * takes), so of two writes of one name the one that finds it held is refused.
 * An empty clipboard is not "copied"; a skipped upload answers a warning naming the file.
 */
class FileManagerNameRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_paste_onto_a_name_another_paste_is_writing_is_refused_and_copies_nothing(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:442 -> files/mv; :493 -> files/cp
            'engine.example.com/api/projects/site1/files/mv' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/cp' => Http::response(['success' => true]),
        ]);
        $writing = $this->nameLock($application, 'public_html/dst/dup.txt');
        $this->assertTrue($writing->get());

        foreach (['copy', 'cut'] as $type) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:162
                ->postJson("/api/file-manager/paste/{$application->id}", [
                    'disk' => 'local',
                    'path' => 'public_html/dst',
                    'clipboard' => ['type' => $type, 'directories' => [], 'files' => ['public_html/src-b/dup.txt']],
                ])
                ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
                ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
                ->assertJsonPath('result.message', 'A file or folder with the same name is already in this folder, so nothing was pasted. Rename or delete it first.');
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv') || str_ends_with($request->url(), '/files/cp'));
        $writing->release();
    }

    public function test_a_paste_releases_the_names_it_locked(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:595 -> files/stat (the destination is a folder)
            'engine.example.com/api/projects/site1/files/stat*' => Http::response(['data' => ['name' => 'dst', 'type' => 'dir']]),
            // Engine: core/app/Http/Controllers/User/FileController.php:493 -> files/cp
            'engine.example.com/api/projects/site1/files/cp' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:162
            ->postJson("/api/file-manager/paste/{$application->id}", [
                'disk' => 'local',
                'path' => 'public_html/dst',
                'clipboard' => ['type' => 'copy', 'directories' => [], 'files' => ['public_html/src-a/dup.txt']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');

        $this->assertTrue($this->nameLock($application, 'public_html/dst/dup.txt')->get());
    }

    public function test_an_upload_without_overwrite_skips_a_name_another_upload_is_writing(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :581 -> files/upload
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);
        $writing = $this->nameLock($application, 'public_html/a.txt');
        $this->assertTrue($writing->get());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:137
            ->call('POST', "/api/file-manager/upload/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'overwrite' => '0', 'names' => ['a.txt']], [], [
                'files' => [UploadedFile::fake()->createWithContent('a.txt', 'second')],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'warning')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'Not uploaded: a.txt. A file or folder with that name is already in this folder: upload it again and choose Overwrite, or rename it first.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/upload'));
        $writing->release();
    }

    public function test_an_empty_clipboard_pastes_nothing_and_says_so(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:493 -> files/cp
            'engine.example.com/api/projects/site1/files/cp' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:162
            ->postJson("/api/file-manager/paste/{$application->id}", [
                'disk' => 'local',
                'path' => 'public_html/dst',
                'clipboard' => ['type' => 'copy', 'directories' => [], 'files' => []],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/files/'));
    }

    public function test_a_folder_that_already_exists_is_not_created_again(): void
    {
        // The Engine's mkdir makes parents, so it answers success for a folder that is already there.
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> files/mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:113
            ->postJson("/api/file-manager/create-directory/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'par'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'A file or folder named par is already in this folder, so no folder was made. Choose another name or delete it first.');

        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/files/mkdir'));
    }

    public function test_a_folder_another_request_is_creating_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> files/mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
        ]);
        $creating = $this->nameLock($application, 'public_html/par');
        $this->assertTrue($creating->get());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:113
            ->postJson("/api/file-manager/create-directory/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'par'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/files/mkdir'));

        $creating->release();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:113
            ->postJson("/api/file-manager/create-directory/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'par'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'dirCreated');
    }

    public function test_a_file_another_request_is_creating_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);
        $creating = $this->nameLock($application, 'public_html/new.txt');
        $this->assertTrue($creating->get());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'new.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:402 (`result.status`)
            ->assertJsonPath('result.status', 'error');
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/files/upload'));

        $creating->release();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'new.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:401 (the alert shows `result.message`)
            ->assertJsonPath('result.message', 'fileCreated');
    }

    public function test_a_rename_to_a_name_longer_than_a_file_name_may_be_is_refused_before_the_engine(): void
    {
        // A name this long would exceed the Engine's URL limit (HTTP 414).
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:170
            ->postJson("/api/file-manager/rename/{$application->id}", [
                'disk' => 'local',
                'oldName' => 'public_html/t2.txt',
                'newName' => 'public_html/'.str_repeat('a', 10000),
                'type' => 'file',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48
            ->assertJsonValidationErrors('newName');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/files/'));
    }

    /** The lock the file manager holds on a home-relative name while it writes it. */
    private function nameLock(Application $application, string $path): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('file-manager:rename:'.$application->id.':'.sha1($path), 60);
    }
}
