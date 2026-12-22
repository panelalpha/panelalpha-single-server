<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A Range past the end of the file is the client's request that cannot be met: it answers 416 with the file's size,
 * as any web server does, never a 502 naming the Engine's status.
 */
class FileManagerUnsatisfiableRangeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function routes(): array
    {
        return [
            'download' => ['download'],
            'stream-file' => ['stream-file'],
        ];
    }

    #[DataProvider('routes')]
    public function test_a_range_past_the_end_of_the_file_answers_416(string $route): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:709 -> files/download (the file response refuses the range)
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('', 416, ['Content-Range' => 'bytes */40'])]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:199
            ->get("/api/file-manager/{$route}/{$application->id}?path=".urlencode('public_html/a.txt'), ['Range' => 'bytes=100-200', 'Accept' => 'application/json'])
            ->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */40');

        $this->assertStringNotContainsString('HTTP 416', (string) $response->getContent());
    }

    public function test_a_range_inside_the_file_still_streams_its_part(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FileController.php:709 -> files/download
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('0123456789', 206, [
            'Content-Type' => 'video/mp4',
            'Content-Range' => 'bytes 0-9/40',
        ])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:199
            ->get("/api/file-manager/stream-file/{$application->id}?path=".urlencode('public_html/a.mp4'), ['Range' => 'bytes=0-9'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-9/40');
    }
}
