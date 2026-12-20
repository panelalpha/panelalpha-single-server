<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A delete of a domain's document root, or of a folder above it, is refused
 * before anything is removed, as renaming it is: it would take the site down.
 */
class FileManagerDocumentRootDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function servedFolders(): array
    {
        return [
            'the document root' => ['shop.example.org/public_html', 'shop.example.org/public_html'],
            'the domain folder above it' => ['shop.example.org', 'shop.example.org'],
            'the document root with a trailing slash' => ['shop.example.org/public_html/', 'shop.example.org/public_html'],
            'the domain folder with a trailing slash' => ['shop.example.org/', 'shop.example.org'],
            'the document root with a doubled slash' => ['shop.example.org//public_html', 'shop.example.org/public_html'],
            'the document root through dot segments' => ['./shop.example.org/cache/../public_html/.', 'shop.example.org/public_html'],
        ];
    }

    #[DataProvider('servedFolders')]
    public function test_a_folder_a_domain_serves_is_not_deleted(string $path, string $named): void
    {
        $this->assertDeleteRefused('/shop.example.org/public_html', $path, $named);
    }

    public function test_a_document_root_the_engine_spells_with_extra_slashes_is_not_deleted(): void
    {
        $this->assertDeleteRefused('/shop.example.org//public_html/', 'shop.example.org/public_html', 'shop.example.org/public_html');
    }

    /**
     * The Engine remove is recursive whatever the item is called, so the
     * caller's `type` never decides whether the guard looks at a path.
     */
    #[DataProvider('servedFolders')]
    public function test_a_folder_a_domain_serves_is_not_deleted_when_the_caller_calls_it_a_file(string $path, string $named): void
    {
        $this->assertDeleteRefused('/shop.example.org/public_html', $path, $named, 'file');
    }

    public function test_a_file_beside_the_document_root_is_still_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine('/shop.example.org/public_html');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [['path' => 'shop.example.org/public_html/index.php', 'type' => 'file']]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }

    public function test_an_absolute_path_is_refused_as_invalid_before_anything_is_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [['path' => '/shop.example.org/public_html']]])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-response.ts:59
            ->assertJsonValidationErrors(['path' => 'Invalid path.']);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }

    private function assertDeleteRefused(string $documentRoot, string $path, string $named, ?string $type = null): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine($documentRoot);
        $item = array_filter(['path' => $path, 'type' => $type], static fn (?string $value): bool => $value !== null);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:156
            ->postJson("/api/file-manager/delete/{$application->id}", ['disk' => 'local', 'items' => [$item]])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'error')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', $named.' holds the files a domain of this project serves, so it was not deleted. Delete the files inside it instead.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/remove'));
    }

    private function fakeEngine(string $documentRoot): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:60 -> index, `details.document_root` from the home
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['domain' => 'shop.example.org', 'type' => 'main', 'details' => ['document_root' => $documentRoot]],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:95 -> files/remove
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['success' => true]),
        ]);
    }
}
