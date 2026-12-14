<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\Feature\ClientArea\Jobs\JobFixtures;
use Tests\TestCase;

/**
 * A restart of the panel's container while a worker runs a job: the job's row
 * stays reserved, and the long connection's `retry_after` (1900 s) would keep a
 * cut-off WordPress install "in progress" for half an hour. The entrypoint hands
 * such rows back before the workers start (`queue:release-reserved`), so the
 * first worker runs the install again, or fails it through
 * `InstallWordPressJob::failed()` once it has no tries left.
 *
 * @see src/entrypoint.sh
 */
final class ReservedQueueJobsAtStartTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    public function test_an_install_cut_off_on_its_last_try_fails_as_soon_as_the_workers_start(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $application = $this->bareApplication(['status' => 'pending']);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => ['url' => 'https://site1.example.com', 'title' => 'My blog'],
        ]);
        InstallWordPressJob::dispatch($application->id);

        // The worker took the job, then the container stopped under it.
        $taken = Queue::connection(InstallWordPressJob::CONNECTION)->pop(InstallWordPressJob::INSTALLS_QUEUE);
        $this->assertNotNull($taken);
        $this->assertSame(1, DB::table('jobs')->whereNotNull('reserved_at')->count());
        DB::table('jobs')->update(['attempts' => (new InstallWordPressJob($application->id))->tries]);

        // The next start: the entrypoint step, then a worker of the installs queue.
        $this->artisan('queue:release-reserved')->assertSuccessful();
        $this->artisan('queue:work', [
            'connection' => InstallWordPressJob::CONNECTION,
            '--queue' => InstallWordPressJob::INSTALLS_QUEUE,
            '--once' => true,
            '--tries' => 1,
        ]);

        $install = WordPressInstall::query()->where('application_id', $application->id)->sole();
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $install->error);
        $this->assertSame(0, DB::table('jobs')->count());
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE && $event->isError);
    }

    public function test_only_reservations_are_released(): void
    {
        $now = now()->getTimestamp();
        DB::table('jobs')->insert([
            ['queue' => 'installs', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - 10, 'available_at' => $now - 10, 'created_at' => $now - 10],
            ['queue' => 'engine-tasks', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now + 60, 'created_at' => $now],
        ]);

        $this->artisan('queue:release-reserved')
            ->expectsOutput('Released 1 reserved queue job(s).')
            ->assertSuccessful();

        $rows = DB::table('jobs')->orderBy('id')->get(['attempts', 'reserved_at', 'available_at']);
        $this->assertNull($rows[0]->reserved_at);
        // The attempt the stopped worker made still counts.
        $this->assertSame(1, (int) $rows[0]->attempts);
        // A delayed job keeps its delay.
        $this->assertSame($now + 60, (int) $rows[1]->available_at);
    }

    public function test_the_entrypoint_releases_them_after_the_migrations_and_before_the_workers(): void
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $step = strpos($script, 'php artisan queue:release-reserved');

        $this->assertNotFalse($step);
        $this->assertGreaterThan((int) strpos($script, 'php artisan migrate --force'), $step);
        $this->assertLessThan((int) strpos($script, 'exec supervisord'), $step);
    }
}
