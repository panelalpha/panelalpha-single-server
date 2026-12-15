<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\ClientArea\Console\CachePageSpeedCommand;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Sync\PerformanceScoreBackfill;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The loading-speed scores of projects no deploy has measured: projects from
 * before the panel stored scores, mirrored or imported ones, and failed
 * measurements. `client-area:cache-pagespeed --missing-only` queues their
 * measurement (the old panel's `applications:cache-pagespeed --missing-only`:
 * the active apps without cached PageSpeed data); the daily schedule runs it
 * with a limit, spaced on the long queue and quiet on failure.
 */
class PerformanceScoreBackfillTest extends TestCase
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
     * Mirror the Engine projects for one user.
     *
     * @param  array<string, array<string, mixed>>  $projects  username => Engine project overrides
     * @return array<string, Application> username => mirror row
     */
    private function mirror(User $user, array $projects): array
    {
        $this->configureEngine();
        $items = [];
        $id = 10;
        foreach ($projects as $username => $overrides) {
            $items[] = $this->engineProject($id++, $username, $overrides);
        }
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => $items]),
        ]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $rows = [];
        foreach (array_keys($projects) as $username) {
            $rows[$username] = Application::query()->where('engine_username', $username)->firstOrFail();
        }

        return $rows;
    }

    /**
     * @param  array<string, Application>  $rows
     * @return list<int>
     */
    private static function ids(array $rows, string ...$usernames): array
    {
        $ids = array_map(static fn (string $username): int => $rows[$username]->id, $usernames);
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private static function pushedIds(): array
    {
        $ids = Queue::pushed(RefreshProjectScreenshotJob::class)
            ->map(static fn (RefreshProjectScreenshotJob $job): int => $job->applicationId)
            ->values()
            ->all();
        sort($ids);

        return $ids;
    }

    public function test_missing_only_queues_the_active_projects_without_both_scores(): void
    {
        $rows = $this->mirror(User::factory()->create(), [
            'never' => [],
            'measured' => [],
            'mobile-failed' => [],
            'suspended' => ['status' => 'suspended'],
        ]);
        $rows['measured']->forceFill(['performance_score' => ['desktop' => 0.9, 'mobile' => 0.7]])->save();
        $rows['mobile-failed']->forceFill(['performance_score' => ['desktop' => 0.8, 'mobile' => null]])->save();
        Queue::fake();

        $this->artisan(CachePageSpeedCommand::NAME, ['--missing-only' => true])->assertSuccessful();

        $this->assertSame(self::ids($rows, 'never', 'mobile-failed'), self::pushedIds());
        Queue::assertPushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->quiet
            && $job->queue === RefreshProjectScreenshotJob::QUEUE
            && $job->connection === 'database-long');
    }

    public function test_a_limited_run_queues_that_many_spaced_on_the_long_queue(): void
    {
        $this->mirror(User::factory()->create(), ['site1' => [], 'site2' => [], 'site3' => []]);
        Queue::fake();

        $this->artisan(CachePageSpeedCommand::NAME, ['--missing-only' => true, '--limit' => 2])->assertSuccessful();

        $delays = Queue::pushed(RefreshProjectScreenshotJob::class)
            ->map(static fn (RefreshProjectScreenshotJob $job): mixed => $job->delay)
            ->values()
            ->all();
        sort($delays);
        // One measurement at a time: a user's install queued meanwhile waits for one at most.
        $this->assertSame([
            RefreshProjectScreenshotJob::DELAY_SECONDS,
            RefreshProjectScreenshotJob::DELAY_SECONDS + PerformanceScoreBackfill::SPACING_SECONDS,
        ], $delays);
    }

    public function test_without_missing_only_every_active_project_is_measured_again(): void
    {
        $rows = $this->mirror(User::factory()->create(), ['site1' => [], 'site2' => [], 'off' => ['status' => 'suspended']]);
        $rows['site2']->forceFill(['performance_score' => ['desktop' => 0.9, 'mobile' => 0.7]])->save();
        Queue::fake();

        $this->artisan(CachePageSpeedCommand::NAME)->assertSuccessful();

        $this->assertSame(self::ids($rows, 'site1', 'site2'), self::pushedIds());
        // An operator's full run reports its failures, as after a deploy.
        Queue::assertNotPushed(RefreshProjectScreenshotJob::class, static fn (RefreshProjectScreenshotJob $job): bool => $job->quiet);
    }

    public function test_nothing_to_measure_and_a_bad_limit(): void
    {
        $rows = $this->mirror(User::factory()->create(), ['site1' => []]);
        $rows['site1']->forceFill(['performance_score' => ['desktop' => 0.9, 'mobile' => 0.7]])->save();
        Queue::fake();

        $this->artisan(CachePageSpeedCommand::NAME, ['--missing-only' => true])
            ->expectsOutput('No projects to measure.')
            ->assertSuccessful();
        $this->artisan(CachePageSpeedCommand::NAME, ['--limit' => '0'])
            ->expectsOutput('--limit must be a positive number.')
            ->assertFailed();

        Queue::assertNothingPushed();
    }

    public function test_the_daily_schedule_runs_the_missing_only_backfill_with_a_limit(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->description === 'cache-missing-pagespeed',
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertStringContainsString(CachePageSpeedCommand::NAME, (string) $events[0]->command);
        $this->assertStringContainsString('--missing-only', (string) $events[0]->command);
        $this->assertStringContainsString('--limit='.PerformanceScoreBackfill::DAILY_LIMIT, (string) $events[0]->command);
    }

    public function test_the_backfill_measurement_stores_the_scores(): void
    {
        $rows = $this->mirror(User::factory()->create(), ['site1' => []]);
        Http::fake([
            self::LIGHTHOUSE => static function (HttpRequest $request) {
                if ($request['desktop_preset'] === true) {
                    // Engine: core/app/Http/Controllers/LighthouseController.php:54 -> LighthouseController::generateReport (the full report)
                    return Http::response(['data' => [
                        'categories' => ['performance' => ['score' => 0.91]],
                        'audits' => ['final-screenshot' => ['details' => ['data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0jpeg")]]],
                    ]]);
                }

                // Engine: core/app/Http/Controllers/LighthouseController.php:156 -> LighthouseController::summary (`summary`: the scores only)
                return Http::response(['data' => ['categories' => ['performance' => ['score' => 0.55]]]]);
            },
        ]);

        RefreshProjectScreenshotJob::dispatchSync($rows['site1']->id, quiet: true);

        $this->assertSame(['desktop' => 0.91, 'mobile' => 0.55], $rows['site1']->fresh()?->performanceScore());
    }

    public function test_a_quiet_measurement_of_a_site_that_is_down_reports_nothing(): void
    {
        $rows = $this->mirror(User::factory()->create(), ['site1' => []]);
        Http::fake([
            // Engine: core/app/Http/Controllers/LighthouseController.php:103 -> LighthouseController::generateReport (502 when Lighthouse failed)
            self::LIGHTHOUSE => Http::response(['message' => 'lighthouse failed'], 502),
        ]);
        Exceptions::fake();

        RefreshProjectScreenshotJob::dispatchSync($rows['site1']->id, quiet: true);

        Exceptions::assertNothingReported();
        $this->assertSame(['desktop' => null, 'mobile' => null], $rows['site1']->fresh()?->performanceScore());

        // After a deploy the same failure is reported.
        RefreshProjectScreenshotJob::dispatchSync($rows['site1']->id);

        // The Engine's 502 is an EngineRequestException.
        Exceptions::assertReported(EngineRequestException::class);
    }
}
