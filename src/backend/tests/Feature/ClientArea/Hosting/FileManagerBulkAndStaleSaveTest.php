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
 * A bulk delete or zip calls the Engine once per item, so it stops at its time budget (nginx answers 504
 * after 60 s) and answers its error; nothing runs on after the answer.
 */
class FileManagerBulkAndStaleSaveTest extends TestCase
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

    public function test_a_bulk_delete_past_its_time_budget_stops_and_answers_its_error(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        config(['client-area.file_manager_bulk_seconds' => 0]);
        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [
                ['path' => 'public_html/a.txt', 'type' => 'file'],
                ['path' => 'public_html/b.txt', 'type' => 'file'],
                ['path' => 'public_html/c.txt', 'type' => 'file'],
            ]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'The time for one request ran out: only the first 1 of 3 items were deleted, up to public_html/a.txt. Still there: public_html/b.txt and the items after it. Delete them again to remove the rest.')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107 (new: the paths that are gone, for an API client; the CA reads the folder again)
            ->assertJsonPath('deleted', ['public_html/a.txt']);

        Http::assertSentCount(1);
    }

    public function test_a_bulk_delete_an_engine_error_stops_says_what_was_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::sequence()
            ->push(['success' => true])
            ->push(['message' => 'Server Error'], 500)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [
                ['path' => 'public_html/a.txt', 'type' => 'file'],
                ['path' => 'public_html/b.txt', 'type' => 'file'],
                ['path' => 'public_html/c.txt', 'type' => 'file'],
            ]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'Only the first 1 of 3 items were deleted, up to public_html/a.txt. Deleting public_html/b.txt failed, and the items after it were not tried.')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107 (new: the paths that are gone, for an API client; the CA reads the folder again)
            ->assertJsonPath('deleted', ['public_html/a.txt']);

        Http::assertSentCount(2);
    }

    public function test_the_wait_for_another_change_counts_in_the_time_of_a_bulk_delete(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        config(['client-area.file_manager_bulk_seconds' => 1]);
        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true])]);
        // Another change holds the project's files until after the whole budget has passed.
        Cache::lock('file-manager:tree:'.$application->id, 2)->get();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [
                ['path' => 'public_html/a.txt', 'type' => 'file'],
                ['path' => 'public_html/b.txt', 'type' => 'file'],
            ]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107 (new: the paths that are gone, for an API client; the CA reads the folder again)
            ->assertJsonPath('deleted', ['public_html/a.txt']);

        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/remove')));
    }

    public function test_a_bulk_delete_inside_its_time_budget_deletes_every_item(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [
                ['path' => 'public_html/a.txt', 'type' => 'file'],
                ['path' => 'public_html/b.txt', 'type' => 'file'],
            ]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');

        Http::assertSentCount(2);
    }

    public function test_a_bulk_zip_past_its_time_budget_stops_and_removes_the_archive_it_began(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        config(['client-area.file_manager_bulk_seconds' => 0]);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :196 -> files/zip; :95 -> files/remove
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/zip' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:178
            ->postJson("/api/file-manager/zip/{$application->id}", [
                'path' => 'public_html',
                'name' => 'many.zip',
                'elements' => ['directories' => [], 'files' => ['public_html/a.txt', 'public_html/b.txt', 'public_html/c.txt']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'The time for one request ran out, so no archive was made. Choose fewer items, or zip the folder that holds them.');

        $zips = Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/zip'));
        $this->assertCount(1, $zips, 'the zip went on past its time budget');
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/files/remove')
            && ($request['path'] ?? null) === 'public_html/many.zip');
    }

    public function test_a_bulk_paste_past_its_time_budget_stops_and_says_what_was_pasted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        config(['client-area.file_manager_bulk_seconds' => 1]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :595 -> files/stat
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/stat*' => Http::response(['data' => ['type' => 'dir']]),
            'engine.example.com/api/projects/site1/files/cp' => function () {
                usleep(600_000);

                // Engine: core/app/Http/Controllers/User/FileController.php:442 -> files/cp
                return Http::response(['success' => true]);
            },
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:165
            ->postJson("/api/file-manager/paste/{$application->id}", ['disk' => 'local', 'path' => 'backup', 'clipboard' => [
                'type' => 'copy', 'directories' => [], 'files' => ['a.txt', 'b.txt', 'c.txt', 'd.txt'],
            ]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'The time for one request ran out: only the first 2 of 4 items were copied, up to b.txt. Not pasted: c.txt and the items after it. Select those again to paste the rest.')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107 (new: the paths that were pasted, for an API client; the CA reads the folder again)
            ->assertJsonPath('pasted', ['a.txt', 'b.txt']);

        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/cp')));
    }

    public function test_a_paste_that_runs_out_of_time_while_it_checks_the_names_pastes_nothing(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        config(['client-area.file_manager_bulk_seconds' => 0]);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
        Http::fake(['engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:165
            ->postJson("/api/file-manager/paste/{$application->id}", ['disk' => 'local', 'path' => 'backup', 'clipboard' => ['type' => 'cut', 'directories' => [], 'files' => ['a.txt', 'b.txt']]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'The time for one request ran out before anything was pasted. Choose fewer items, or the folder that holds them.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv'));
    }

    public function test_the_editor_save_of_a_file_deleted_since_it_was_opened_does_not_write_it_back(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :665 -> files/upload
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:151
            ->call('POST', "/api/file-manager/update-file/{$application->id}", [
                'path' => 'public_html',
                'name' => 'cf.txt',
            ], [], ['file' => UploadedFile::fake()->createWithContent('cf.txt', "VERSION-1\n")], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'Cannot update file.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/upload'));
    }

    public function test_an_unzip_folder_name_that_is_refused_is_keyed_by_folder(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:185
            ->postJson("/api/file-manager/unzip/{$application->id}", ['path' => 'public_html/many.zip', 'folder' => 'a/b'])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48
            ->assertJsonValidationErrors('folder')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:185
            ->assertJsonMissingValidationErrors('name');

        Http::assertNothingSent();
    }
}
