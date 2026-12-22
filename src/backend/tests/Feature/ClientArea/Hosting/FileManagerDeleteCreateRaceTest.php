<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\FileManagerService;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A folder delete and a file create inside that folder never both succeed with the folder still there: the Engine's
 * write makes a missing folder again, so a create whose folder a delete removed meanwhile is refused, and a delete
 * does not run while a create is writing.
 */
class FileManagerDeleteCreateRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const array FOLDER = [['path' => 'public_html/f', 'type' => 'dir']];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_create_whose_folder_a_delete_removed_meanwhile_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $deleted = null;
        Http::fake([
            'engine.example.com/api/projects/site1/files/exists*' => function () use ($application, &$deleted) {
                $deleted ??= $this->deleteFolder($application);

                // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
                return Http::response(['exists' => false]);
            },
            // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html/f', 'name' => 'new.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'public_html/f was deleted while the file was being made, so no file was made.');

        $this->assertSame('success', $deleted['result']['status'] ?? null);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/upload'));
    }

    public function test_a_delete_does_not_run_while_a_create_is_writing_in_the_folder(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        config(['client-area.file_manager_tree_wait_seconds' => 0]);
        $deleted = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/upload' => function () use ($application, &$deleted) {
                $deleted ??= $this->deleteFolder($application);

                // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
                return Http::response(['success' => true]);
            },
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html/f', 'name' => 'new.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');

        $this->assertSame('error', $deleted['result']['status'] ?? null);
        $this->assertSame('Another change to these files is still running, so nothing was changed. Try again in a moment.', $deleted['result']['message'] ?? null);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }

    /**
     * The folder delete of a second request, made while the create's Engine call runs.
     *
     * @return array<string, mixed>
     */
    private function deleteFolder(Application $application): array
    {
        return app(FileManagerService::class)->delete($application, self::FOLDER);
    }
}
