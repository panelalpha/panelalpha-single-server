<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A rename or a cut of a domain's document root, or of a folder above it, is refused before anything is moved, as
 * its delete is: the domain would point at a folder that is not there any more.
 */
class FileManagerDocumentRootMoveTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:60 -> index, `details.document_root` from the home
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['domain' => 'shop.example.org', 'type' => 'main', 'details' => ['document_root' => '/shop.example.org/public_html']],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false, 'path' => '/x']),
            // Engine: core/app/Http/Controllers/User/FileController.php:595 -> files/stat (the destination is a folder)
            'engine.example.com/api/projects/site1/files/stat*' => Http::response(['data' => ['type' => 'dir']]),
            // Engine: core/app/Http/Controllers/User/FileController.php:442 -> files/mv
            'engine.example.com/api/projects/site1/files/mv' => Http::response(['success' => true]),
        ]);

        return $application;
    }

    public function test_the_document_root_is_not_renamed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:173
            ->postJson("/api/file-manager/rename/{$application->id}", [
                'disk' => 'local', 'oldName' => 'shop.example.org/public_html', 'newName' => 'shop.example.org/public_html2', 'type' => 'dir',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'shop.example.org/public_html holds the files a domain of this project serves, so it was not renamed. Rename the files inside it instead.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv'));
    }

    public function test_the_domain_folder_above_it_is_not_renamed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:173
            ->postJson("/api/file-manager/rename/{$application->id}", [
                'disk' => 'local', 'oldName' => 'shop.example.org/', 'newName' => 'shop-old', 'type' => 'dir',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv'));
    }

    public function test_the_document_root_is_not_cut_and_pasted_elsewhere(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:165
            ->postJson("/api/file-manager/paste/{$application->id}", [
                'disk' => 'local', 'path' => 'backup', 'clipboard' => ['type' => 'cut', 'directories' => ['shop.example.org/public_html'], 'files' => []],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'shop.example.org/public_html holds the files a domain of this project serves, so nothing was moved. Move the files inside it instead.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv'));
    }

    public function test_a_folder_inside_the_document_root_is_still_renamed_and_moved(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:173
            ->postJson("/api/file-manager/rename/{$application->id}", [
                'disk' => 'local', 'oldName' => 'shop.example.org/public_html/images', 'newName' => 'shop.example.org/public_html/media', 'type' => 'dir',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'renamed');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:165
            ->postJson("/api/file-manager/paste/{$application->id}", [
                'disk' => 'local', 'path' => 'backup', 'clipboard' => ['type' => 'cut', 'directories' => ['shop.example.org/public_html/media'], 'files' => []],
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', 'Moved!');

        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/mv')));
    }
}
