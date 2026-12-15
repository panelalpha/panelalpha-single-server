<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A name a folder can hold (255 bytes) can be created as a file too, as it can be as a folder or by a rename; the
 * Engine's upload alone takes no more than 233 bytes. An archive name whose `.zip` makes it longer than 255 bytes is
 * refused before the Engine is asked.
 */
class FileManagerLongNamesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_create_file_makes_a_255_byte_name(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $name = str_repeat('n', 251).'.txt';
        // The multipart body is read in the fake: after the request its stream is consumed.
        $uploadBodies = [];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists (nothing of that name yet)
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false, 'path' => '/public_html/'.$name]),
            // Engine: core/app/Http/Controllers/User/FileController.php:595 -> files/stat (no folder of that name)
            'engine.example.com/api/projects/site1/files/stat*' => Http::response(['message' => 'Invalid path'], 404),
            // Engine: core/app/Http/Controllers/User/FileController.php:442 -> files/mv
            'engine.example.com/api/projects/site1/files/mv' => Http::response(['success' => true]),
            'engine.example.com/api/projects/site1/files/upload' => function ($request) use (&$uploadBodies) {
                $uploadBodies[] = $request->body();

                // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
                return Http::response(['success' => true]);
            },
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => $name])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success')
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->assertJsonPath('file.path', 'public_html/'.$name);

        // The Engine never gets the long name as an upload's name, only as the move's destination.
        $this->assertCount(1, $uploadBodies);
        $this->assertStringContainsString('filename=".panelalpha-upload-', $uploadBodies[0]);
        $this->assertStringNotContainsString($name, $uploadBodies[0]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/files/mv')
            && str_starts_with((string) ($request['source_path'] ?? ''), 'public_html/.panelalpha-upload-')
            && ($request['dest_path'] ?? null) === 'public_html/'.$name);
    }

    public function test_create_file_still_uploads_a_short_name_directly(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists (nothing of that name yet)
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false, 'path' => '/public_html/a.txt']),
            // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => str_repeat('a', 229).'.txt'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/files/mv'));
    }

    public function test_zip_refuses_a_name_that_dot_zip_makes_too_long(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:181
            ->postJson("/api/file-manager/zip/{$application->id}", [
                'disk' => 'local', 'path' => 'public_html', 'name' => str_repeat('z', 255), 'elements' => ['files' => ['public_html/index.html'], 'directories' => []],
            ])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48 (the 422's `message` in the notification)
            ->assertJsonValidationErrors(['name' => 'The archive name is 259 bytes long with .zip added; it may be at most 255 bytes. Choose a shorter name.']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/files/'));
    }
}
