<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A file or folder name may start or end with a space (`x ` next to `x`; apps, SFTP and WordPress
 * plugins make such names). The file manager's paths and names skip TrimStrings and go as listed.
 */
class FileManagerSpacedNamesTest extends TestCase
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

    public function test_delete_removes_the_name_with_the_trailing_space_not_its_trimmed_twin(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
        Http::fake(['engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", [
                'disk' => 'local',
                'items' => [['type' => 'file', 'path' => 'public_html/h24bc1/x ']],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'deleted');

        $paths = Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/remove'))
            ->map(fn (array $pair) => $pair[0]['path'] ?? null)
            ->all();
        $this->assertSame(['public_html/h24bc1/x '], $paths);
    }

    public function test_rename_moves_the_name_with_the_trailing_space(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // rename() checks the destination first, then moves it.
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :442 -> files/mv
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false, 'path' => '/public_html/ y']),
            'engine.example.com/api/projects/site1/files/mv' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:170
            ->postJson("/api/file-manager/rename/{$application->id}", [
                'disk' => 'local',
                'oldName' => 'public_html/x ',
                'newName' => 'public_html/ y',
                'type' => 'file',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'renamed');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/files/mv')
            && ($request['source_path'] ?? null) === 'public_html/x '
            && ($request['dest_path'] ?? null) === 'public_html/ y');
    }

    public function test_create_file_keeps_the_leading_space_of_the_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists; :581 -> files/upload
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false, 'path' => '/public_html/ lead2.txt']),
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => ' lead2.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->assertJsonPath('file.path', 'public_html/ lead2.txt');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/files/exists')
            && ($request['path'] ?? null) === 'public_html/ lead2.txt');
    }

    public function test_a_name_of_only_spaces_is_still_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => '   '])
            ->assertStatus(422);

        // syncedApplication() itself records GET /api/projects, so only the
        // file calls are counted: none may reach the Engine.
        $this->assertCount(0, Http::recorded(fn ($request) => str_contains($request->url(), '/files/')));
    }
}
