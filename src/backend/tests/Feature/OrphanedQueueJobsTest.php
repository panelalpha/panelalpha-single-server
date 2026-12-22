<?php

namespace Tests\Feature;

use App\Support\QueueJobOwners;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\Feature\ClientArea\Jobs\JobFixtures;
use Tests\TestCase;

/**
 * A queue worker killed while the container keeps running (an out-of-memory
 * kill, `pkill`): supervisord starts a new worker at once, but the job stays
 * reserved until the long connection's `retry_after` (1900 s). The scheduled
 * `queue:release-reserved --orphaned` hands back the job of a worker whose
 * process is gone, so the install runs again or fails within a minute.
 */
final class OrphanedQueueJobsTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    /** @var list<resource> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (QueueJobOwners::startTime((int) getmypid()) === null) {
            $this->markTestSkipped('Needs a /proc process table.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            proc_terminate($child, 9);
            proc_close($child);
        }
        parent::tearDown();
    }

    public function test_the_install_of_a_killed_worker_is_handed_back_and_its_attempt_still_counts(): void
    {
        $job = $this->takeInstall();
        $worker = $this->startWorker();
        QueueJobOwners::own(InstallWordPressJob::CONNECTION, $job, $worker['pid']);

        $this->artisan('queue:release-reserved', ['--orphaned' => true])
            ->expectsOutput('Released 0 reserved queue job(s).')
            ->assertSuccessful();
        $this->assertNotNull(DB::table('jobs')->sole()->reserved_at);

        $this->kill($worker['process']);
        $this->artisan('queue:release-reserved', ['--orphaned' => true])
            ->expectsOutput('Released 1 reserved queue job(s).')
            ->assertSuccessful();

        $row = DB::table('jobs')->sole();
        $this->assertNull($row->reserved_at);
        $this->assertSame(1, (int) $row->attempts);
    }

    public function test_an_install_cut_off_on_its_last_try_fails_within_the_sweep(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $job = $this->takeInstall(attemptsBefore: (new InstallWordPressJob(0))->tries - 1);
        $worker = $this->startWorker();
        QueueJobOwners::own(InstallWordPressJob::CONNECTION, $job, $worker['pid']);
        $this->kill($worker['process']);

        $this->artisan('queue:release-reserved', ['--orphaned' => true])->assertSuccessful();
        $this->artisan('queue:work', [
            'connection' => InstallWordPressJob::CONNECTION,
            '--queue' => InstallWordPressJob::INSTALLS_QUEUE,
            '--once' => true,
            '--tries' => 1,
        ]);

        $install = WordPressInstall::query()->sole();
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $install->error);
        $this->assertSame(0, DB::table('jobs')->count());
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE && $event->isError);
    }

    public function test_a_running_worker_keeps_its_job(): void
    {
        $job = $this->takeInstall();
        event(new JobProcessing(InstallWordPressJob::CONNECTION, $job));

        $this->artisan('queue:release-reserved', ['--orphaned' => true])
            ->expectsOutput('Released 0 reserved queue job(s).')
            ->assertSuccessful();

        $this->assertNotNull(DB::table('jobs')->sole()->reserved_at);
    }

    public function test_a_job_taken_again_since_the_worker_died_is_left_to_its_new_worker(): void
    {
        $job = $this->takeInstall();
        $worker = $this->startWorker();
        QueueJobOwners::own(InstallWordPressJob::CONNECTION, $job, $worker['pid']);
        $this->kill($worker['process']);
        // retry_after passed and another worker took it before the sweep.
        DB::table('jobs')->update(['reserved_at' => now()->getTimestamp() + 5, 'attempts' => 2]);

        $this->artisan('queue:release-reserved', ['--orphaned' => true])
            ->expectsOutput('Released 0 reserved queue job(s).')
            ->assertSuccessful();

        $this->assertNotNull(DB::table('jobs')->sole()->reserved_at);
    }

    public function test_a_reservation_without_a_recorded_worker_is_left_alone(): void
    {
        $now = now()->getTimestamp();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - 10, 'available_at' => $now - 10, 'created_at' => $now - 10]);

        $this->artisan('queue:release-reserved', ['--orphaned' => true])
            ->expectsOutput('Released 0 reserved queue job(s).')
            ->assertSuccessful();

        $this->assertNotNull(DB::table('jobs')->sole()->reserved_at);
    }

    public function test_the_sweep_runs_every_minute(): void
    {
        $events = array_filter(
            app(Schedule::class)->events(),
            static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'queue:release-reserved') && str_contains((string) $event->command, '--orphaned'),
        );

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', array_values($events)[0]->expression);
    }

    private function takeInstall(int $attemptsBefore = 0): DatabaseJob
    {
        $application = $this->bareApplication(['status' => 'pending']);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => ['url' => 'https://site1.example.com', 'title' => 'My blog'],
        ]);
        InstallWordPressJob::dispatch($application->id);
        DB::table('jobs')->update(['attempts' => $attemptsBefore]);

        $job = Queue::connection(InstallWordPressJob::CONNECTION)->pop(InstallWordPressJob::INSTALLS_QUEUE);
        $this->assertInstanceOf(DatabaseJob::class, $job);

        return $job;
    }

    /**
     * A process that stands in for the worker that took the job.
     *
     * @return array{process: resource, pid: int}
     */
    private function startWorker(): array
    {
        $process = proc_open(['sleep', '60'], [], $pipes);
        $this->assertIsResource($process);
        $this->children[] = $process;
        $pid = proc_get_status($process)['pid'];
        $this->assertNotNull(QueueJobOwners::startTime($pid));

        return ['process' => $process, 'pid' => $pid];
    }

    /**
     * @param  resource  $process
     */
    private function kill($process): void
    {
        proc_terminate($process, 9);
        while (proc_get_status($process)['running']) {
            usleep(10_000);
        }
        proc_close($process);
        $this->children = array_values(array_filter($this->children, static fn ($child): bool => $child !== $process));
    }
}
