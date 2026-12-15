<?php

namespace Tests\Feature\ClientArea\Deploy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `ScreenshotService::capture()`: a fresh screenshot of any page of a project,
 * from the same Lighthouse run the thumbnail refresh makes
 * (`POST lighthouse/generate-report`, Engine
 * core/app/Http/Controllers/LighthouseController.php:57-123), read into a
 * `PageScreenshot` – the whole page, its first screen, the document's status –
 * without touching the stored thumbnail. A path that would leave the project's
 * host asks the Engine nothing.
 */
final class ScreenshotCaptureTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** A 1×1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_a_capture_reads_the_whole_page_its_first_screen_and_its_status(): void
    {
        $application = $this->project();
        $thumbnailTime = $application->fresh()?->screenshot_time;
        $this->fakeLighthouse();

        $shot = app(ScreenshotService::class)->capture($application, '/menu?lang=en');

        $this->assertNotNull($shot);
        $this->assertSame('https://site1.example.com/menu?lang=en', $shot->url);
        $this->assertSame('https://site1.example.com/menu?lang=en', $shot->finalUrl);
        $this->assertSame(200, $shot->statusCode);
        $this->assertTrue($shot->desktop);
        $this->assertNotNull($shot->fullPage);
        $this->assertSame(['image/png', self::PNG, 1, 1], [$shot->fullPage->mimeType, $shot->fullPage->base64, $shot->fullPage->width, $shot->fullPage->height]);
        $this->assertNotNull($shot->firstScreen);
        $this->assertSame('image/jpeg', $shot->firstScreen->mimeType);
        $this->assertNull($shot->runtimeError);

        // The thumbnail's request on the page asked for; the thumbnail is untouched.
        $this->assertSame([['url' => 'https://site1.example.com/menu?lang=en', 'desktop_preset' => true, 'summary' => false]], $this->lighthouseCalls());
        Storage::disk('local')->assertMissing("screenshots/{$application->id}.jpg");
        $this->assertSame($thumbnailTime, $application->fresh()?->screenshot_time);
    }

    public function test_a_mobile_capture_of_a_page_lighthouse_could_not_load_reports_why(): void
    {
        $application = $this->project();
        $this->fakeLighthouse($this->report('https://site1.example.com/gone', [
            'fullPageScreenshot' => null,
            'runWarnings' => ['The page loaded too slowly.', ''],
            'runtimeError' => ['code' => 'ERRORED_DOCUMENT_REQUEST', 'message' => 'Lighthouse was unable to reliably load the page you requested. (Status code: 404)'],
        ], 404));

        $shot = app(ScreenshotService::class)->capture($application, '/gone', desktop: false);

        $this->assertNotNull($shot);
        $this->assertFalse($shot->desktop);
        $this->assertSame(404, $shot->statusCode);
        $this->assertNull($shot->fullPage);
        $this->assertNotNull($shot->firstScreen);
        $this->assertStringContainsString('Status code: 404', (string) $shot->runtimeError);
        $this->assertSame(['The page loaded too slowly.'], $shot->warnings);
        $this->assertSame([['url' => 'https://site1.example.com/gone', 'desktop_preset' => false, 'summary' => false]], $this->lighthouseCalls());
    }

    public function test_a_path_that_would_leave_the_projects_host_asks_the_engine_nothing(): void
    {
        $application = $this->project();
        $this->fakeLighthouse();

        foreach (['', 'menu', '//other.example.org/', '/a b', "/a\tb", '/a\\b', "/a\x00", '/'.str_repeat('a', 2000)] as $path) {
            $this->assertNull(ScreenshotService::pageUrl($application, $path), $path);
            $this->assertNull(app(ScreenshotService::class)->capture($application, $path), $path);
        }
        $this->assertSame('https://site1.example.com/', ScreenshotService::pageUrl($application, '/'));

        // A project without an address yet has no page to capture.
        $application->forceFill(['domain' => null])->save();
        $this->assertNull(app(ScreenshotService::class)->capture($application->fresh() ?? $application));

        $this->assertSame([], $this->lighthouseCalls());
    }

    public function test_a_page_the_engine_refuses_is_a_validation_exception(): void
    {
        $application = $this->project();
        Http::fake([
            // Engine: core/app/Http/Controllers/LighthouseController.php:109 -> generateReport(), 422 a page that redirected off the Engine's domains
            'engine.example.com/api/lighthouse/generate-report' => Http::response(['message' => 'The page redirected to https://example.org/, which is not a domain hosted on this engine; the report is withheld.'], 422),
        ]);

        try {
            app(ScreenshotService::class)->capture($application);
            $this->fail('A refused page must throw.');
        } catch (EngineValidationException $e) {
            $this->assertStringContainsString('which is not a domain hosted on this engine', $e->getMessage());
        }
    }

    private function project(): Application
    {
        return Application::query()->create([
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_project_id' => 10,
            'engine_username' => 'site1',
            'name' => 'site1',
            'domain' => 'site1.example.com',
            'status' => 'active',
        ]);
    }

    /**
     * A full Lighthouse result (`summary: false`) of a page: its document's
     * status, the first-screen JPEG and the whole-page PNG.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function report(string $url, array $overrides = [], int $status = 200): array
    {
        return array_replace([
            'requestedUrl' => $url,
            'mainDocumentUrl' => $url,
            'finalDisplayedUrl' => $url,
            'runWarnings' => [],
            'audits' => [
                'final-screenshot' => ['details' => ['type' => 'screenshot', 'timing' => 661, 'data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0first-screen")]],
                'network-requests' => ['details' => ['items' => [
                    ['url' => 'https://site1.example.com/style.css', 'resourceType' => 'Stylesheet', 'statusCode' => 200],
                    ['url' => $url, 'resourceType' => 'Document', 'statusCode' => $status, 'mimeType' => 'text/html'],
                ]]],
            ],
            'fullPageScreenshot' => ['screenshot' => ['data' => 'data:image/png;base64,'.self::PNG, 'width' => 1, 'height' => 1], 'nodes' => []],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>|null  $report  the report every run answers; by default the report of the URL asked for
     */
    private function fakeLighthouse(?array $report = null): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/LighthouseController.php:122 -> generateReport(), {data: the Lighthouse result}
            'engine.example.com/api/lighthouse/generate-report' => fn (Request $request) => Http::response([
                'data' => $report ?? $this->report((string) ($request->data()['url'] ?? '')),
            ]),
        ]);
    }

    /**
     * The bodies of the Lighthouse runs the Engine was asked for.
     *
     * @return list<array<string, mixed>>
     */
    private function lighthouseCalls(): array
    {
        return array_values(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/api/lighthouse/generate-report'))
            ->map(static fn (array $pair): array => $pair[0]->data())
            ->all());
    }
}
