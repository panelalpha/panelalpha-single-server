<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A path that is too long or too deep is refused at once with a field error, before any Engine call: the Engine
 * checks a path folder by folder and reads it from its query string, so such a path ended in a 503 after half a
 * minute or a 502 naming the Engine's HTTP status.
 */
class FileManagerPathBoundsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unboundedPaths(): array
    {
        return [
            'thousands of folders' => [str_repeat('zzz/', 3000).'zzz', 'The path is longer than 2048 bytes.'],
            'too deep' => [str_repeat('zzz/', 267).'zzz', 'The path is more than 64 folders deep.'],
        ];
    }

    #[DataProvider('unboundedPaths')]
    public function test_create_file_refuses_the_path_before_asking_the_engine(string $path, string $message): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $sent = count(Http::recorded());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => $path, 'name' => 'x'])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48 (the 422's `message` in the notification)
            ->assertJsonValidationErrors(['path' => $message]);

        Http::assertSentCount($sent);
    }

    public function test_a_listing_of_a_too_deep_path_is_refused_before_asking_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $sent = count(Http::recorded());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:86
            ->getJson("/api/file-manager/content/{$application->id}?disk=local&path=".urlencode(str_repeat('zzz/', 100)))
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48 (the 422's `message` in the notification)
            ->assertJsonValidationErrors(['path' => 'The path is more than 64 folders deep.']);

        Http::assertSentCount($sent);
    }

    public function test_a_new_file_at_the_bounds_still_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $path = str_repeat('z/', 62).str_repeat('d', 255);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists (nothing of that name yet)
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:581 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => $path, 'name' => 'x'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', 'success');
    }
}
