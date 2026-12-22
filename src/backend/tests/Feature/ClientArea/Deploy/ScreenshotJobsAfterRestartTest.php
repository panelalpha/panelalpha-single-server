<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Jobs\Application\RetryProjectThumbnailJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A panel update stops the container while the long worker takes a
 * screenshot, and the Engine gives the stop at most 30 s. The entrypoint hands
 * the reserved row back (`queue:release-reserved`) and the first worker takes
 * the screenshot again. An exception, or a run cut off on its last try, still
 * fails it once.
 *
 * @see src/entrypoint.sh
 */
final class ScreenshotJobsAfterRestartTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    public function test_a_deploy_screenshot_cut_off_by_a_stop_is_taken_when_the_workers_start(): void
    {
        $application = $this->application();
        RefreshProjectScreenshotJob::dispatch($application->id);
        $this->travel(RefreshProjectScreenshotJob::DELAY_SECONDS + 1)->seconds();
        $this->stopTheContainerDuringTheJob();

        $this->startTheWorkers();

        $this->assertGreaterThan(0, $application->fresh()?->screenshotTime());
        $this->assertQueueEmptyWithoutFailures();
    }

    public function test_a_thumbnail_refresh_cut_off_by_a_stop_runs_again_when_the_workers_start(): void
    {
        $application = $this->application();
        ThumbnailRefreshStatus::pending($application->id);
        RefreshProjectScreenshotJob::dispatch($application->id, thumbnailOnly: true);
        $this->stopTheContainerDuringTheJob();

        $this->startTheWorkers();

        $this->assertSame(ThumbnailRefreshStatus::DONE, ThumbnailRefreshStatus::of($application)['status']);
        Storage::disk('local')->assertExists("screenshots/{$application->id}.jpg");
        $this->assertQueueEmptyWithoutFailures();
    }

    public function test_a_thumbnail_retry_cut_off_by_a_stop_runs_again_when_the_workers_start(): void
    {
        $application = $this->application();
        RetryProjectThumbnailJob::dispatch($application->id);
        $this->stopTheContainerDuringTheJob();

        $this->startTheWorkers();

        $this->assertGreaterThan(0, $application->fresh()?->screenshotTime());
        $this->assertQueueEmptyWithoutFailures();
    }

    public function test_a_thumbnail_refresh_cut_off_on_its_last_try_fails_when_the_workers_start(): void
    {
        $application = $this->application();
        ThumbnailRefreshStatus::pending($application->id);
        RefreshProjectScreenshotJob::dispatch($application->id, thumbnailOnly: true);
        $this->stopTheContainerDuringTheJob();
        DB::table('jobs')->update(['attempts' => (new RefreshProjectScreenshotJob($application->id, thumbnailOnly: true))->tries]);

        $this->startTheWorkers();

        $this->assertSame(ThumbnailRefreshStatus::FAILED, ThumbnailRefreshStatus::of($application)['status']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_thumbnail_refresh_that_throws_fails_at_once(): void
    {
        $application = $this->application();
        ThumbnailRefreshStatus::pending($application->id);
        RefreshProjectScreenshotJob::dispatch($application->id, thumbnailOnly: true);
        Storage::shouldReceive('disk')->andThrow(new \RuntimeException('No space left on device'));

        $this->work();

        $this->assertSame(ThumbnailRefreshStatus::FAILED, ThumbnailRefreshStatus::of($application)['status']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    /** A synced project without a thumbnail, whose Lighthouse run returns one. */
    private function application(): Application
    {
        $application = $this->syncedApplication(User::factory()->create());
        // Engine: core/app/Http/Controllers/LighthouseController.php:57 -> LighthouseController::generateReport (the full report)
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => Http::response(['data' => [
            'audits' => ['final-screenshot' => ['details' => ['data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0jpeg")]]],
        ]])]);

        return $application;
    }

    /** The long worker took the job, then the container stopped under it. */
    private function stopTheContainerDuringTheJob(): void
    {
        $this->assertNotNull(Queue::connection('database-long')->pop(RefreshProjectScreenshotJob::QUEUE));
        $this->assertSame(1, DB::table('jobs')->whereNotNull('reserved_at')->count());
    }

    /** The next start: the entrypoint step, then the long worker. */
    private function startTheWorkers(): void
    {
        $this->artisan('queue:release-reserved')->assertSuccessful();
        $this->work();
    }

    /** One job of the long worker's screenshot queue, with the worker's `--tries=1` (src/config/supervisord.conf). */
    private function work(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database-long',
            '--queue' => RefreshProjectScreenshotJob::QUEUE,
            '--once' => true,
            '--tries' => 1,
        ]);
    }

    private function assertQueueEmptyWithoutFailures(): void
    {
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
