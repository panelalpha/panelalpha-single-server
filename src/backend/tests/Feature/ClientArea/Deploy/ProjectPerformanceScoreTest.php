<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The loading-speed card's scores (`performance_score.desktop|mobile`, 0..1).
 * The old panel cached them when a deploy finished (old
 * `CacheInstancePageSpeed` -> `Application::cacheWebsiteDetails()`, desktop
 * and mobile Lighthouse runs); here the screenshot job that a deploy queues
 * keeps the desktop score of its report and runs Lighthouse once more for
 * mobile. The project answer reads the stored scores, so no page asks the
 * Engine. The thumbnail refresh button leaves them alone (old
 * `cacheWebsiteDetails(screenshotOnly: true)`).
 *
 * Engine: core/app/Http/Controllers/LighthouseController.php (the report runs
 * `--only-categories=performance`, so `categories.performance.score` is the
 * one category).
 */
class ProjectPerformanceScoreTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const LIGHTHOUSE = 'engine.example.com/api/lighthouse/generate-report';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    /**
     * A full desktop report (`summary: false`): the thumbnail, the score and
     * the document's network request.
     *
     * @return array<string, mixed>
     */
    private function desktopReport(?float $score, int $status = 200): array
    {
        // Engine: core/app/Http/Controllers/LighthouseController.php:54 -> LighthouseController::generateReport (the Lighthouse result)
        return [
            'categories' => ['performance' => ['id' => 'performance', 'title' => 'Performance', 'score' => $score]],
            'audits' => [
                'final-screenshot' => ['details' => ['data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0jpeg-bytes")]],
                'network-requests' => ['details' => ['items' => [
                    ['url' => 'https://site1.example.com/', 'resourceType' => 'Document', 'statusCode' => $status],
                ]]],
            ],
            'mainDocumentUrl' => 'https://site1.example.com/',
        ];
    }

    /**
     * The Engine's answers: the desktop report, and the mobile `summary`.
     *
     * @param  array<string, mixed>  $desktop
     * @param  array<string, mixed>|null  $mobile  null: the mobile run fails (502)
     */
    private function fakeLighthouse(array $desktop, ?array $mobile): void
    {
        Http::fake([
            self::LIGHTHOUSE => static function (HttpRequest $request) use ($desktop, $mobile) {
                if ($request['desktop_preset'] === true) {
                    // Engine: core/app/Http/Controllers/LighthouseController.php:54 -> LighthouseController::generateReport (the full report)
                    return Http::response(['data' => $desktop]);
                }
                if ($mobile === null) {
                    // Engine: core/app/Http/Controllers/LighthouseController.php:103 -> LighthouseController::generateReport (502 when Lighthouse failed)
                    return Http::response(['message' => 'lighthouse failed'], 502);
                }

                // Engine: core/app/Http/Controllers/LighthouseController.php:156 -> LighthouseController::summary (`summary`: the scores only)
                return Http::response(['data' => $mobile]);
            },
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectAnswer(User $user, Application $application): array
    {
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk();

        return (array) $response->json('data.performance_score');
    }

    public function test_the_deploy_screenshot_stores_the_desktop_and_mobile_scores(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeLighthouse($this->desktopReport(0.93), ['categories' => ['performance' => ['title' => 'Performance', 'score' => 0.61]]]);

        RefreshProjectScreenshotJob::dispatchSync($application->id);

        Storage::disk('local')->assertExists("screenshots/{$application->id}.jpg");
        // The mobile run is a summary: the score alone.
        Http::assertSent(static fn (HttpRequest $request): bool => $request['desktop_preset'] === false && $request['summary'] === true);
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:247 (performance_score)
        $this->assertSame(['desktop' => 0.93, 'mobile' => 0.61], $this->projectAnswer($user, $application));
    }

    public function test_an_unmeasured_project_answers_no_scores(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (a null score is no data)
        $this->assertSame(['desktop' => null, 'mobile' => null], $this->projectAnswer($user, $application));
    }

    public function test_an_error_page_keeps_the_scores_measured_before(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['performance_score' => ['desktop' => 0.9, 'mobile' => 0.7]])->save();
        $this->fakeLighthouse($this->desktopReport(0.99, status: 502), ['categories' => ['performance' => ['score' => 0.99]]]);

        RefreshProjectScreenshotJob::dispatchSync($application->id);

        // No mobile run for a site that answers an error.
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request['desktop_preset'] === false);
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (desktop, mobile)
        $this->assertSame(['desktop' => 0.9, 'mobile' => 0.7], $this->projectAnswer($user, $application));
    }

    public function test_a_failed_mobile_run_keeps_the_desktop_score(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeLighthouse($this->desktopReport(0.88), null);

        RefreshProjectScreenshotJob::dispatchSync($application->id);

        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (both are needed for the rings)
        $this->assertSame(['desktop' => 0.88, 'mobile' => null], $this->projectAnswer($user, $application));
    }

    public function test_the_thumbnail_refresh_leaves_the_scores_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['performance_score' => ['desktop' => 0.5, 'mobile' => 0.4]])->save();
        $this->fakeLighthouse($this->desktopReport(0.95), ['categories' => ['performance' => ['score' => 0.95]]]);

        // The job the refresh button queues (`POST /projects/{id}/refresh-thumbnail`).
        RefreshProjectScreenshotJob::dispatchSync($application->id, thumbnailOnly: true);

        Http::assertNotSent(static fn (HttpRequest $request): bool => $request['desktop_preset'] === false);
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (desktop, mobile)
        $this->assertSame(['desktop' => 0.5, 'mobile' => 0.4], $this->projectAnswer($user, $application));
    }

    public function test_the_score_is_read_only_from_a_report_that_measured_the_page(): void
    {
        $this->assertSame(0.42, ScreenshotService::performanceScore(['categories' => ['performance' => ['score' => 0.42]]]));
        $this->assertSame(1.0, ScreenshotService::performanceScore(['categories' => ['performance' => ['score' => 1]]]));
        $this->assertSame(0.42, ScreenshotService::performanceScore([
            'runtimeError' => ['code' => 'NO_ERROR', 'message' => ''],
            'categories' => ['performance' => ['score' => 0.42]],
        ]));
        $this->assertNull(ScreenshotService::performanceScore([
            'runtimeError' => ['code' => 'ERRORED_DOCUMENT_REQUEST', 'message' => 'Lighthouse was unable to reliably load the page'],
            'categories' => ['performance' => ['score' => 0.42]],
        ]));
        $this->assertNull(ScreenshotService::performanceScore(['categories' => ['performance' => ['score' => null]]]));
        $this->assertNull(ScreenshotService::performanceScore([]));
    }
}
