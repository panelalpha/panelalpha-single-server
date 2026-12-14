<?php

namespace App\Support;

use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The scheduler's `withoutOverlapping()` lock, with a lifetime that fits the task.
 *
 * Laravel holds the lock for 1,440 minutes by default; a scheduler that dies without releasing it leaves it
 * in the database cache, which outlives the container, so an every-minute task would not run for a day.
 * A task that keeps the default gets {@see LOCK_INTERVALS} of its own interval (between {@see MIN_MINUTES}
 * and the default); a task that names its own lifetime keeps it.
 */
final class ScheduleOverlapMutex extends CacheEventMutex
{
    /** Laravel's `withoutOverlapping()` default, in minutes. */
    public const int FRAMEWORK_DEFAULT_MINUTES = 1440;

    /** How many of the task's intervals an orphaned lock blocks it at most. */
    public const int LOCK_INTERVALS = 2;

    /** Room for a slow run of a short-interval task before a second one may start. */
    public const int MIN_MINUTES = 10;

    public function create(Event $event): bool
    {
        $seconds = self::minutes($event) * 60;
        $store = $this->cache->store($this->store);
        if ($this->shouldUseLocks($store->getStore())) {
            return $store->getStore()->lock($event->mutexName(), $seconds)->acquire();
        }

        return $store->add($event->mutexName(), true, $seconds);
    }

    /** How long the task's lock is held at most. */
    public static function minutes(Event $event): int
    {
        if ((int) $event->expiresAt !== self::FRAMEWORK_DEFAULT_MINUTES) {
            return (int) $event->expiresAt;
        }

        $interval = self::intervalMinutes($event);

        return $interval === null
            ? self::FRAMEWORK_DEFAULT_MINUTES
            : max(self::MIN_MINUTES, min(self::FRAMEWORK_DEFAULT_MINUTES, self::LOCK_INTERVALS * $interval));
    }

    /** Minutes between two runs of the task, null when its expression has no next run. */
    private static function intervalMinutes(Event $event): ?int
    {
        try {
            $cron = new CronExpression($event->expression);
            $timezone = $event->timezone instanceof DateTimeZone ? $event->timezone->getName() : (string) ($event->timezone ?: 'UTC');
            $next = $cron->getNextRunDate(Carbon::now(), 0, false, $timezone);
            $after = $cron->getNextRunDate($next, 0, false, $timezone);
        } catch (Throwable) {
            return null;
        }

        return max(1, intdiv($after->getTimestamp() - $next->getTimestamp(), 60));
    }
}
