<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * GET /projects/{id}/screenshot(.jpg), POST /projects/{id}/refresh-thumbnail
 * (queued; the job asks the Engine's Lighthouse) and its GET status.
 * @see packages/client-area/src/apis/Instances.js:141 (screenshot_url)
 * @see Engine core/routes/api.php:487 (lighthouse/generate-report)
 */
class ScreenshotTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    /** A tiny valid JPG data URI as Lighthouse returns it. */
    private function dataUri(): string
    {
        return 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0jpeg-bytes");
    }

    /** The Engine's Lighthouse answer with the thumbnail. */
    private function fakeLighthouse(): void
    {
        // Engine: core/app/Http/Controllers/LighthouseController.php:57 -> LighthouseController::generateReport
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => Http::response(['data' => [
            'audits' => ['final-screenshot' => ['details' => ['data' => $this->dataUri()]]],
        ]])]);
    }

    public function test_refresh_thumbnail_queues_the_refresh_and_answers_202_without_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake([RefreshProjectScreenshotJob::class]);
        // No Engine stub: the request must not reach the Engine (preventStrayRequests).
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:29
        // CA reads: src/frontend/client-area/src/entities/project/use-thumbnail-refresh.ts:60 (the refresh's answer; the status keys are new)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/refresh-thumbnail")
            ->assertStatus(202)
            ->assertExactJson(['status' => 'pending', 'screenshot_time' => 0]);

        $this->assertCount($sent, Http::recorded());
        Queue::assertPushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->applicationId === $application->id
            && $job->thumbnailOnly
            && ! $job->quiet
            && $job->queue === RefreshProjectScreenshotJob::QUEUE
            && $job->connection === 'database-long'
            && $job->delay === null);
    }

    public function test_the_instances_alias_queues_the_refresh_too(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake([RefreshProjectScreenshotJob::class]);

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:29
        $this->actingAs($user)
            ->postJson("/api/instances/{$application->id}/refresh-thumbnail")
            ->assertStatus(202);

        Queue::assertPushed(RefreshProjectScreenshotJob::class, 1);
    }

    public function test_a_second_click_while_the_refresh_waits_queues_nothing_more(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $other = Application::query()->create([
            'engine_id' => $application->engine_id,
            'engine_username' => 'site2',
            'domain' => 'site2.example.com',
            'status' => 'active',
        ]);
        Queue::fake([RefreshProjectScreenshotJob::class]);

        // A deploy's measurement waiting for the project does not hold the user's refresh back.
        RefreshProjectScreenshotJob::dispatch($application->id);
        foreach ([$application, $application, $other] as $project) {
            // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:29
            $this->actingAs($user)
                ->postJson("/api/projects/{$project->id}/refresh-thumbnail")
                ->assertStatus(202);
        }

        Queue::assertPushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->applicationId === $application->id && $job->thumbnailOnly);
        $this->assertCount(1, Queue::pushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->applicationId === $application->id && $job->thumbnailOnly));
        $this->assertCount(1, Queue::pushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->applicationId === $application->id && ! $job->thumbnailOnly));
        $this->assertCount(1, Queue::pushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->applicationId === $other->id));
    }

    public function test_the_status_is_pending_until_the_job_stores_the_screenshot(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake([RefreshProjectScreenshotJob::class]);

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:29
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/refresh-thumbnail")->assertStatus(202);

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:35 (the status of the refresh it queued)
        // CA reads: src/frontend/client-area/src/entities/project/use-thumbnail-refresh.ts:60 (the CA refreshes the picture once it is done)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/refresh-thumbnail")
            ->assertOk()
            ->assertExactJson(['status' => 'pending', 'screenshot_time' => 0]);

        // The queued job runs (the queue is faked, so run it here).
        $this->fakeLighthouse();
        (new RefreshProjectScreenshotJob($application->id, thumbnailOnly: true))->handle(app(ScreenshotService::class));

        $time = $application->fresh()?->screenshotTime();
        $this->assertGreaterThan(0, $time);
        Storage::disk('local')->assertExists("screenshots/{$application->id}.jpg");
        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:35 (the status of the refresh it queued)
        // CA reads: src/frontend/client-area/src/entities/project/use-thumbnail-refresh.ts:60 (the CA refreshes the picture once it is done)
        $this->actingAs($user)
            ->getJson("/api/instances/{$application->id}/refresh-thumbnail")
            ->assertOk()
            ->assertExactJson(['status' => 'done', 'screenshot_time' => $time]);
    }

    /**
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function engineFailures(): array
    {
        return [
            // Engine: core/app/Http/Controllers/LighthouseController.php:57 -> LighthouseController::generateReport (Lighthouse failed)
            'Lighthouse failed' => [static fn (): mixed => Http::response(['message' => 'lighthouse failed'], 502)],
            // Defensive (not an Engine shape): the Engine does not answer in time (a cURL timeout) or at all.
            'Engine unreachable' => [static fn (): mixed => Http::failedConnection()],
            // Defensive (not an Engine shape): a report without a final screenshot.
            'no screenshot' => [static fn (): mixed => Http::response(['data' => ['audits' => []]])],
        ];
    }

    #[DataProvider('engineFailures')]
    public function test_an_engine_failure_sets_failed_with_a_neutral_message(\Closure $answer): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['screenshot_time' => 1700000000])->save();
        ThumbnailRefreshStatus::pending($application->id);
        // Engine: core/app/Http/Controllers/LighthouseController.php:57 -> LighthouseController::generateReport (the answers of engineFailures(), each cited there)
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => $answer()]);

        RefreshProjectScreenshotJob::dispatchSync($application->id, thumbnailOnly: true);

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:35 (the status of the refresh it queued)
        // CA reads: src/frontend/client-area/src/entities/project/use-thumbnail-refresh.ts:60 (the error alert the CA shows)
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/refresh-thumbnail")
            ->assertOk()
            ->assertExactJson(['status' => 'failed', 'screenshot_time' => 1700000000, 'message' => 'The screenshot is currently unavailable.']);

        // The old picture stays; the Engine's error and host never reach the user.
        $this->assertStringNotContainsString('engine.example.com', (string) $response->getContent());
        Storage::disk('local')->assertMissing("screenshots/{$application->id}.jpg");
    }

    /**
     * A project deleted while its screenshot waited: the Engine answers 422 "not a domain hosted on this engine".
     * There is no page to picture, so the job ends without one and is not a failure.
     */
    public function test_a_project_the_engine_no_longer_hosts_leaves_no_failed_job(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        ThumbnailRefreshStatus::pending($application->id);
        // Engine: core/app/Http/Controllers/LighthouseController.php:57 (the URL is not a domain of this engine)
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => Http::response([
            'message' => $application->url().' is not a domain hosted on this engine.',
        ], 422)]);

        RefreshProjectScreenshotJob::dispatchSync($application->id, thumbnailOnly: true);

        $this->assertSame('failed', ThumbnailRefreshStatus::of($application)['status']);
        Storage::disk('local')->assertMissing("screenshots/{$application->id}.jpg");
    }

    public function test_a_deploy_measurement_of_a_project_the_engine_no_longer_hosts_ends_without_a_screenshot(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['screenshot_time' => 1700000000])->save();
        // Engine: core/app/Http/Controllers/LighthouseController.php:57 (the URL is not a domain of this engine)
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => Http::response([
            'message' => $application->url().' is not a domain hosted on this engine.',
        ], 422)]);

        RefreshProjectScreenshotJob::dispatchSync($application->id);

        $this->assertSame(1700000000, $application->refresh()->screenshot_time);
        Storage::disk('local')->assertMissing("screenshots/{$application->id}.jpg");
    }

    public function test_a_refresh_job_that_dies_sets_failed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        ThumbnailRefreshStatus::pending($application->id);

        (new RefreshProjectScreenshotJob($application->id, thumbnailOnly: true))->failed(new \RuntimeException('timed out'));

        $this->assertSame('failed', ThumbnailRefreshStatus::of($application)['status']);
    }

    public function test_a_deploy_measurement_leaves_the_refresh_status_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        ThumbnailRefreshStatus::pending($application->id);

        (new RefreshProjectScreenshotJob($application->id))->failed(new \RuntimeException('timed out'));

        $this->assertSame('pending', ThumbnailRefreshStatus::of($application)['status']);
    }

    public function test_the_status_without_a_refresh_is_done_with_the_stored_time(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['screenshot_time' => 1700000000])->save();

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:35 (the status of a refresh)
        // CA reads: src/frontend/client-area/src/entities/project/use-thumbnail-refresh.ts:60
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/refresh-thumbnail")
            ->assertOk()
            ->assertExactJson(['status' => 'done', 'screenshot_time' => 1700000000]);
    }

    public function test_the_refresh_and_its_status_need_the_refresh_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake([RefreshProjectScreenshotJob::class]);
        $this->denyPrivilege('general.refresh_thumbnail');

        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:29
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/refresh-thumbnail")->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-thumbnail.api.ts:35 (the status of the refresh)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/refresh-thumbnail")->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_each_lighthouse_run_of_a_refresh_waits_two_minutes(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $spy = $this->spyEngineTimeout($application);
        $this->fakeLighthouse();

        RefreshProjectScreenshotJob::dispatchSync($application->id, thumbnailOnly: true);

        // Not the client's default 30 s, which a slow site's report outlasts.
        $this->assertSame(ScreenshotService::REFRESH_TIMEOUT_SECONDS, $spy->requestedTimeout);
        // Pin the literals too, so changing a constant fails here.
        $this->assertSame(120, ScreenshotService::REFRESH_TIMEOUT_SECONDS);
        // The job outlasts the desktop run and the mobile one back to back.
        $job = new RefreshProjectScreenshotJob($application->id);
        $this->assertGreaterThan(2 * ScreenshotService::REFRESH_TIMEOUT_SECONDS, $job->timeout);
        $this->assertGreaterThan($job->timeout, $job->uniqueFor);
    }

    public function test_screenshot_jpg_serves_stored_image_or_a_placeholder(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // No screenshot yet -> 1x1 GIF placeholder, never a broken image.
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/screenshot.jpg")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/gif');

        Storage::disk('local')->put("screenshots/{$application->id}.jpg", 'jpeg-bytes');

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/screenshot.jpg")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            // A per-user resource: shared caches must not store it.
            ->assertHeader('Cache-Control', 'max-age=604800, private');
    }

    /** A browser that has the picture revalidates it and gets no bytes; a new picture is a new ETag. */
    public function test_screenshot_jpg_answers_304_to_a_browser_that_has_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Storage::disk('local')->put("screenshots/{$application->id}.jpg", 'jpeg-bytes');

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $first = $this->actingAs($user)->get("/api/projects/{$application->id}/screenshot.jpg")->assertOk();
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertNotNull($first->headers->get('Last-Modified'));
        $this->assertSame('jpeg-bytes', $first->getContent());

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $again = $this->actingAs($user)->get("/api/projects/{$application->id}/screenshot.jpg", ['If-None-Match' => $etag]);
        $again->assertStatus(304);
        $this->assertSame('', $again->getContent());
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)->get("/api/projects/{$application->id}/screenshot.jpg", ['If-Modified-Since' => (string) $first->headers->get('Last-Modified')])->assertStatus(304);

        // A new picture is served in full again.
        Storage::disk('local')->put("screenshots/{$application->id}.jpg", 'new-jpeg-bytes!');
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        // CA reads: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143 (the picture an <img> shows)
        $this->actingAs($user)->get("/api/projects/{$application->id}/screenshot.jpg", ['If-None-Match' => $etag])->assertOk()->assertSee('new-jpeg-bytes!');
    }

    public function test_screenshot_returns_base64_payload(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Storage::disk('local')->put("screenshots/{$application->id}.jpg", 'jpeg-bytes');

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/screenshot")
            ->assertOk()
            ->assertJsonPath('base64', base64_encode('jpeg-bytes'));
    }

    public function test_screenshot_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-resource.ts:442
        $this->get('/api/projects/1/screenshot.jpg')->assertUnauthorized();
    }
}
