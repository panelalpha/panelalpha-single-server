<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `stream-file`, the media players' source, serves only audio and video inline; anything else
 * (an uploaded HTML or SVG) is a download, so no answer runs as a document on the panel's origin.
 */
class FileManagerStreamFileTypeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeDownload(string $contentType): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:709 -> files/download
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('<script>alert(1)</script>', 200, [
            'Content-Type' => $contentType,
        ])]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function activeFiles(): array
    {
        return [
            'html' => ['public_html/x.html', 'text/html; charset=utf-8'],
            'svg' => ['public_html/x.svg', 'image/svg+xml'],
            'xml' => ['public_html/x.xml', 'application/xml'],
            'no type' => ['public_html/x', ''],
        ];
    }

    #[DataProvider('activeFiles')]
    public function test_a_file_that_is_not_audio_or_video_is_sent_as_a_download(string $path, string $contentType): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeDownload($contentType);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:199
            ->get("/api/file-manager/stream-file/{$application->id}?path=".urlencode($path))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_a_video_still_streams_inline_for_the_player(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeDownload('video/mp4');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:199
            ->get("/api/file-manager/stream-file/{$application->id}?path=".urlencode('public_html/a.mp4'))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeaderMissing('Content-Disposition');
    }
}
