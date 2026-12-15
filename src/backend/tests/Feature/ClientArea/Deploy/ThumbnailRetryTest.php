<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Jobs\Application\RetryProjectThumbnailJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus;
use PanelAlpha\ClientArea\Sync\ThumbnailRetry;
use PanelAlpha\EngineClient\EngineHealth;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Projects without a thumbnail get one more try every five minutes
 * ({@see ThumbnailRetry}): at most two queued at once on the long queue,
 * each backed off after a failure up to once a day, skipped while their
 * Engine is down or a screenshot of them waits or runs. The retry is the
 * thumbnail alone, quiet, and leaves the user's refresh status alone.
 */
class ThumbnailRetryTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const LIGHTHOUSE = 'engine.example.com/api/lighthouse/generate-report';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->freezeTime();
    }

    /**
     * Mirror the Engine projects for one user.
     *
     * @param  list<string>  $usernames
     * @return array<string, Application> username => mirror row
     */
    private function mirror(array $usernames): array
    {
        $this->configureEngine();
        $items = [];
        foreach ($usernames as $i => $username) {
            $items[] = $this->engineProject(10 + $i, $username);
        }
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => $items]),
        ]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs(User::factory()->create())->getJson('/api/projects')->assertOk();

        $rows = [];
        foreach ($usernames as $username) {
            $rows[$username] = Application::query()->where('engine_username', $username)->firstOrFail();
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    private static function pushedIds(): array
    {
        return Queue::pushed(RetryProjectThumbnailJob::class)
            ->map(static fn (RetryProjectThumbnailJob $job): int => $job->applicationId)
            ->values()
            ->all();
    }

    /** Let the queued retries end, as the worker would after running them. */
    private static function finishQueued(): void
    {
        foreach (Queue::pushed(RetryProjectThumbnailJob::class) as $job) {
            Cache::lock(UniqueLock::getKey($job))->forceRelease();
        }
    }

    /** Run the retry as the long worker would (the queue is faked). */
    private static function work(int $applicationId): void
    {
        $job = new RetryProjectThumbnailJob($applicationId);
        app()->call([$job, 'handle']);
        Cache::lock(UniqueLock::getKey($job))->forceRelease();
    }

    /** Whether the faked Lighthouse run reaches the site. */
    private bool $siteUp = true;

    /** The Engine's Lighthouse answer: the report with its screenshot while the site is up, a failure while it is not. */
    private function fakeLighthouse(bool $siteUp): void
    {
        $this->siteUp = $siteUp;
        Http::fake([
            self::LIGHTHOUSE => function () {
                if (! $this->siteUp) {
                    // Engine: core/app/Http/Controllers/LighthouseController.php:101 -> LighthouseController::generateReport (502 when Lighthouse failed)
                    return Http::response(['message' => 'lighthouse failed'], 502);
                }

                // Engine: core/app/Http/Controllers/LighthouseController.php:57 -> LighthouseController::generateReport (the full report)
                return Http::response(['data' => [
                    'audits' => ['final-screenshot' => ['details' => ['data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0jpeg")]]],
                ]]);
            },
        ]);
    }

    /**
     * Move the clock on. The panel's own project is looked up again once a
     * day ({@see \PanelAlpha\ClientArea\Support\SelfProject}): it stays none.
     */
    private function later(int $seconds): void
    {
        $this->travel($seconds)->seconds();
        $this->rememberNoSelfProject();
    }

    public function test_it_queues_active_projects_without_a_thumbnail_and_skips_the_rest(): void
    {
        $rows = $this->mirror(['bare', 'pictured', 'suspended', 'no-domain', 'replacing', 'template']);
        $rows['pictured']->forceFill(['screenshot_time' => 1_700_000_000])->save();
        $rows['suspended']->forceFill(['status' => 'suspended'])->save();
        $rows['no-domain']->forceFill(['domain' => ''])->save();
        $rows['replacing']->forceFill(['replacing_at' => now()])->save();
        $rows['template']->forceFill(['is_template' => true])->save();
        Queue::fake();

        $this->assertSame([$rows['bare']->id], app(ThumbnailRetry::class)->queue());

        $this->assertSame([$rows['bare']->id], self::pushedIds());
        Queue::assertPushed(RetryProjectThumbnailJob::class, static fn (RetryProjectThumbnailJob $job): bool => $job->queue === RefreshProjectScreenshotJob::QUEUE
            && $job->connection === 'database-long'
            && $job->delay === null);
        Queue::assertNotPushed(RefreshProjectScreenshotJob::class);
        $this->assertSame(['attempts' => 1, 'due' => now()->getTimestamp() + 5 * 60], app(ThumbnailRetry::class)->state($rows['bare']->id));
    }

    public function test_a_run_queues_two_at_most_and_none_while_they_wait(): void
    {
        $rows = $this->mirror(['site1', 'site2', 'site3']);
        Queue::fake();
        $retry = app(ThumbnailRetry::class);

        $this->assertSame([$rows['site1']->id, $rows['site2']->id], $retry->queue());

        // Both still wait on the long queue (their locks are held): nothing more,
        // so retries never pile up behind an install.
        $this->later(10 * 60);
        $this->assertSame([], $retry->queue());

        // They ran: the next run has its two slots back.
        self::finishQueued();
        $this->assertSame([$rows['site3']->id, $rows['site1']->id], $retry->queue());
    }

    public function test_the_longest_due_goes_first(): void
    {
        $rows = $this->mirror(['site1', 'site2', 'site3', 'site4']);
        $retry = app(ThumbnailRetry::class);
        // site4 was never tried, site1 failed long ago and has been due for an hour, site2 just became
        // due, site3 is not due yet.
        Cache::put('client-area:thumbnail-retry:'.$rows['site1']->id, ['attempts' => 4, 'due' => now()->getTimestamp() - 3600], 3600);
        Cache::put('client-area:thumbnail-retry:'.$rows['site2']->id, ['attempts' => 1, 'due' => now()->getTimestamp() - 1], 3600);
        Cache::put('client-area:thumbnail-retry:'.$rows['site3']->id, ['attempts' => 2, 'due' => now()->getTimestamp() + 60], 3600);
        Queue::fake();

        // Never tried (due since forever) before the longest due.
        $this->assertSame([$rows['site4']->id, $rows['site1']->id], $retry->queue());
        self::finishQueued();
        $this->assertSame([$rows['site2']->id], $retry->queue());
    }

    public function test_the_backoff_grows_after_each_failure_up_to_a_day(): void
    {
        $row = $this->mirror(['site1'])['site1'];
        $this->fakeLighthouse(siteUp: false);
        Exceptions::fake();
        $retry = app(ThumbnailRetry::class);
        Queue::fake();

        $waits = [];
        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $this->assertSame([$row->id], $retry->queue(), "attempt {$attempt} is due");
            self::work($row->id);

            $wait = $retry->state($row->id)['due'] - now()->getTimestamp();
            $waits[] = intdiv($wait, 60);

            // Not before its time...
            $this->later($wait - 1);
            $this->assertSame([], $retry->queue());
            // ...and then.
            $this->later(1);
        }

        $this->assertSame([5, 15, 60, 360, 1440, 1440, 1440], $waits);
        $this->assertSame(7, $retry->state($row->id)['attempts']);
        // Failures are expected: nothing reaches the error report.
        Exceptions::assertNothingReported();
    }

    public function test_a_thumbnail_ends_the_retries(): void
    {
        $row = $this->mirror(['site1'])['site1'];
        $retry = app(ThumbnailRetry::class);
        $this->fakeLighthouse(siteUp: false);
        Queue::fake();
        $this->assertSame([$row->id], $retry->queue());
        self::work($row->id);
        $this->assertSame(1, $retry->state($row->id)['attempts']);

        $this->later(5 * 60);
        $this->siteUp = true;
        $this->assertSame([$row->id], $retry->queue());
        self::work($row->id);

        Storage::disk('local')->assertExists("screenshots/{$row->id}.jpg");
        $this->assertSame(now()->getTimestamp(), $row->fresh()?->screenshotTime());
        $this->assertSame(['attempts' => 0, 'due' => 0], $retry->state($row->id));
        // Not a candidate any more: no further run asks the Engine.
        $this->later(86400);
        $this->assertSame([], $retry->queue());
    }

    public function test_a_retry_leaves_the_users_refresh_status_alone(): void
    {
        $row = $this->mirror(['site1'])['site1'];
        $this->fakeLighthouse(siteUp: false);
        // The user asked for a refresh, which is still waiting.
        ThumbnailRefreshStatus::pending($row->id);

        RetryProjectThumbnailJob::dispatchSync($row->id);

        $this->assertSame(ThumbnailRefreshStatus::PENDING, ThumbnailRefreshStatus::of($row->fresh() ?? $row)['status']);
    }

    public function test_a_project_that_got_its_thumbnail_meanwhile_is_not_measured_again(): void
    {
        $row = $this->mirror(['site1'])['site1'];
        $retry = app(ThumbnailRetry::class);
        Queue::fake();
        $retry->queue();
        // A deploy's screenshot ran first.
        $row->forceFill(['screenshot_time' => 1_700_000_000])->save();
        $sent = count(Http::recorded());

        self::work($row->id);

        $this->assertCount($sent, Http::recorded());
        $this->assertSame(['attempts' => 0, 'due' => 0], $retry->state($row->id));
    }

    public function test_a_down_engine_skips_its_projects_only(): void
    {
        $rows = $this->mirror(['site1', 'site2']);
        // On a Multi panel the projects live on several Engines.
        $rows['site2']->forceFill(['engine_id' => 2])->save();
        app(EngineHealth::class)->open($rows['site1']->engine_id);
        Queue::fake();

        $this->assertSame([$rows['site2']->id], app(ThumbnailRetry::class)->queue());
        // Skipped, not attempted: it is first in line once the Engine is back.
        $this->assertSame(['attempts' => 0, 'due' => 0], app(ThumbnailRetry::class)->state($rows['site1']->id));
    }

    public function test_a_screenshot_that_waits_or_runs_is_not_doubled(): void
    {
        $rows = $this->mirror(['deploying', 'refreshing', 'retrying', 'free']);
        // A deploy's screenshot, a user's refresh and an earlier retry hold their unique locks.
        Cache::lock(UniqueLock::getKey(new RefreshProjectScreenshotJob($rows['deploying']->id)), 600)->get();
        Cache::lock(UniqueLock::getKey(new RefreshProjectScreenshotJob($rows['refreshing']->id, thumbnailOnly: true)), 600)->get();
        Cache::lock(UniqueLock::getKey(new RetryProjectThumbnailJob($rows['retrying']->id)), 600)->get();
        Queue::fake();

        $this->assertSame([$rows['free']->id], app(ThumbnailRetry::class)->queue());
        // The locks were read, not taken: the deploy still holds its own, and
        // a deploy of the free project could still queue its screenshot.
        $this->assertFalse(Cache::lock(UniqueLock::getKey(new RefreshProjectScreenshotJob($rows['deploying']->id)), 600)->get());
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new RefreshProjectScreenshotJob($rows['free']->id)), 600)->get());
    }

    public function test_nothing_due_asks_the_engine_nothing(): void
    {
        $rows = $this->mirror(['pictured', 'waiting']);
        $rows['pictured']->forceFill(['screenshot_time' => 1_700_000_000])->save();
        Cache::put('client-area:thumbnail-retry:'.$rows['waiting']->id, ['attempts' => 3, 'due' => now()->getTimestamp() + 600], 3600);
        $sent = count(Http::recorded());
        Queue::fake();

        $this->assertSame([], app(ThumbnailRetry::class)->queue());

        Queue::assertNothingPushed();
        $this->assertCount($sent, Http::recorded());
        $this->assertSame(['attempts' => 3, 'due' => now()->getTimestamp() + 600], app(ThumbnailRetry::class)->state($rows['waiting']->id));
    }

    public function test_the_retry_takes_the_thumbnail_alone(): void
    {
        $row = $this->mirror(['site1'])['site1'];
        $this->fakeLighthouse(siteUp: true);

        RetryProjectThumbnailJob::dispatchSync($row->id);

        // One desktop run: no mobile run, no scores.
        $runs = Http::recorded(static fn (HttpRequest $request): bool => str_contains($request->url(), 'lighthouse/generate-report'));
        $this->assertCount(1, $runs);
        $this->assertTrue($runs->first()[0]['desktop_preset']);
        $this->assertSame(['desktop' => null, 'mobile' => null], $row->fresh()?->performanceScore());
        $this->assertGreaterThan(0, $row->fresh()?->screenshotTime());
    }

    public function test_a_demo_panel_retries_too(): void
    {
        // A Lighthouse report only reads the Engine, which a demo panel allows.
        config(['client-area.demo_mode' => true]);
        $row = $this->mirror(['site1'])['site1'];
        $this->fakeLighthouse(siteUp: true);

        RetryProjectThumbnailJob::dispatchSync($row->id);

        $this->assertGreaterThan(0, $row->fresh()?->screenshotTime());
    }

    public function test_it_is_scheduled_every_five_minutes_without_overlapping(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->description === ThumbnailRetry::SCHEDULE_NAME,
        ));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    public function test_the_limit_keeps_the_long_worker_mostly_free(): void
    {
        // Two thumbnail runs at their longest fit in four of every five minutes.
        $this->assertLessThanOrEqual(4 * 60, ThumbnailRetry::LIMIT * ScreenshotService::REFRESH_TIMEOUT_SECONDS);
        $this->assertSame(1440, ThumbnailRetry::BACKOFF_MINUTES[array_key_last(ThumbnailRetry::BACKOFF_MINUTES)]);
    }
}
