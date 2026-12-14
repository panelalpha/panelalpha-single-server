<?php

namespace Tests\Feature;

use App\Support\ScheduleOverlapMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The scheduler's `withoutOverlapping()` lock lasts two of the task's intervals, at least 10 minutes: with
 * Laravel's default 1,440 minutes a scheduler killed mid-run would stop a minutely task for a day.
 */
class ScheduleOverlapMutexTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_schedule_uses_the_bounded_mutex(): void
    {
        $event = $this->app->make(Schedule::class)->command('inspire')->everyMinute()->withoutOverlapping();

        $this->assertInstanceOf(ScheduleOverlapMutex::class, $event->mutex);
    }

    public function test_an_orphaned_lock_of_an_every_minute_task_expires_after_ten_minutes(): void
    {
        $event = $this->event('* * * * *');

        // The run that took the lock was killed, so nothing releases it.
        $this->assertTrue($event->mutex->create($event));

        $this->travel(9)->minutes();
        $this->assertTrue($event->mutex->exists($event), 'a slow run keeps its lock for 10 minutes');
        $this->assertFalse($event->mutex->create($event));

        $this->travel(2)->minutes();
        $this->assertFalse($event->mutex->exists($event));
        $this->assertTrue($event->mutex->create($event));
    }

    public function test_the_lock_lasts_two_intervals_between_ten_minutes_and_a_day(): void
    {
        $this->assertSame(10, ScheduleOverlapMutex::minutes($this->event('* * * * *')));
        $this->assertSame(10, ScheduleOverlapMutex::minutes($this->event('*/5 * * * *')));
        $this->assertSame(20, ScheduleOverlapMutex::minutes($this->event('*/10 * * * *')));
        $this->assertSame(120, ScheduleOverlapMutex::minutes($this->event('0 * * * *')));
        $this->assertSame(1440, ScheduleOverlapMutex::minutes($this->event('0 0 * * *')));
        $this->assertSame(1440, ScheduleOverlapMutex::minutes($this->event('0 0 * * 0')));
    }

    public function test_a_lifetime_the_task_names_is_kept(): void
    {
        $event = $this->event('*/5 * * * *', 30);
        $this->assertSame(30, ScheduleOverlapMutex::minutes($event));

        $this->assertTrue($event->mutex->create($event));
        $this->travel(29)->minutes();
        $this->assertTrue($event->mutex->exists($event));
        $this->travel(2)->minutes();
        $this->assertFalse($event->mutex->exists($event));
    }

    public function test_no_scheduled_task_keeps_a_lock_for_a_day_unless_it_runs_daily_or_less(): void
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->withoutOverlapping,
        );
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $minutes = ScheduleOverlapMutex::minutes($event);
            $label = $event->description ?? $event->command ?? $event->expression;
            $this->assertLessThanOrEqual(ScheduleOverlapMutex::FRAMEWORK_DEFAULT_MINUTES, $minutes, $label);
            if (! in_array($event->expression, ['0 0 * * *', '0 0 * * 0', '0 0 1 * *'], true)) {
                $this->assertLessThan(ScheduleOverlapMutex::FRAMEWORK_DEFAULT_MINUTES, $minutes, $label);
            }

            $this->assertTrue($event->mutex->create($event), $label);
            $this->travel($minutes + 1)->minutes();
            $this->assertFalse($event->mutex->exists($event), $label.': its lock outlives '.$minutes.' minutes');
            $this->travelBack();
            $event->mutex->forget($event);
        }
    }

    /** A task on the panel's own (database) cache store, as in production. */
    private function event(string $expression, ?int $expiresAt = null): Event
    {
        $schedule = new Schedule;
        $schedule->useCache('database');
        $event = $schedule->command('inspire')->cron($expression)->name('overlap-test-'.$expression);

        return $expiresAt === null ? $event->withoutOverlapping() : $event->withoutOverlapping($expiresAt);
    }
}
