<?php

namespace App\Support;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The worker process that runs each reserved job of a long queue connection.
 *
 * A worker killed on its own (an out-of-memory kill, a crash) is restarted by
 * supervisord within seconds, but its job stays reserved until the
 * connection's `retry_after` (up to an hour): a WordPress install reads "in
 * progress" all that time. The process id and its start time tell when that
 * worker is gone, so `queue:release-reserved --orphaned` hands the job back at
 * once. The workers and the scheduler share one container and its process
 * table.
 */
final class QueueJobOwners
{
    /** A connection with a shorter `retry_after` gets its jobs back soon enough without this. */
    public const int MIN_RETRY_AFTER_SECONDS = 300;

    private const string KEY = 'queue-job-owner:';

    /**
     * Listens after {@see JobOfANewerRelease::handBack()}, which may delete the
     * job. A failure loses only the faster hand-back: the job itself still runs.
     */
    public static function record(JobProcessing $event): void
    {
        $job = $event->job;
        if (! $job instanceof DatabaseJob || $job->isDeleted() || $job->isReleased()) {
            return;
        }
        $pid = getmypid();
        if ($pid === false) {
            return;
        }
        try {
            self::own($event->connectionName, $job, $pid);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Records `$pid` as the process running the job's current reservation.
     */
    public static function own(string $connectionName, DatabaseJob $job, int $pid): void
    {
        $settings = self::settings($connectionName);
        $started = self::startTime($pid);
        if ($settings === null || $started === null) {
            return;
        }

        Cache::put(self::key(self::database($settings), self::table($settings), $job->getJobId()), [
            'host' => gethostname(),
            'pid' => $pid,
            'started' => $started,
            'reserved_at' => self::int($job->getJobRecord()->__get('reserved_at')),
            'attempts' => $job->attempts(),
        ], self::int($settings['retry_after'] ?? null));
    }

    public static function forget(JobProcessed|JobFailed|JobReleasedAfterException $event): void
    {
        $settings = self::settings($event->connectionName);
        if (! $event->job instanceof DatabaseJob || $settings === null) {
            return;
        }

        try {
            Cache::forget(self::key(self::database($settings), self::table($settings), $event->job->getJobId()));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the worker that reserved this row is gone. False whenever that
     * is not known: no owner recorded, another host, a reservation made since,
     * or no process table to read.
     */
    public static function gone(?string $database, string $table, object $row): bool
    {
        $owner = Cache::get(self::key($database, $table, $row->id ?? null));
        if (! is_array($owner) || ($owner['host'] ?? null) !== gethostname()
            || ($owner['reserved_at'] ?? null) !== self::int($row->reserved_at ?? null)
            || ($owner['attempts'] ?? null) !== self::int($row->attempts ?? null)) {
            return false;
        }
        $self = getmypid();
        if ($self === false || self::startTime($self) === null || ! is_int($owner['pid'] ?? null)) {
            return false;
        }

        return self::startTime($owner['pid']) !== ($owner['started'] ?? null);
    }

    /**
     * The process's start time from `/proc/<pid>/stat`, which changes when the
     * id is reused; null for a process that is gone or a zombie. After the
     * command name come the state and, 20th, the start time.
     */
    public static function startTime(int $pid): ?string
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');
        $end = is_string($stat) ? strrpos($stat, ')') : false;
        if (! is_string($stat) || $end === false) {
            return null;
        }
        $fields = explode(' ', trim(substr($stat, $end + 2)));
        if (($fields[0] ?? 'Z') === 'Z' || ! isset($fields[19])) {
            return null;
        }

        return $fields[19];
    }

    /**
     * The connection's settings when it is a database one whose jobs are worth
     * tracking.
     *
     * @return array<string, mixed>|null
     */
    private static function settings(string $connectionName): ?array
    {
        $settings = config('queue.connections.'.$connectionName);
        if (! is_array($settings) || ($settings['driver'] ?? null) !== 'database'
            || self::int($settings['retry_after'] ?? null) < self::MIN_RETRY_AFTER_SECONDS) {
            return null;
        }

        /** @var array<string, mixed> $settings */
        return $settings;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function database(array $settings): ?string
    {
        return is_string($settings['connection'] ?? null) && $settings['connection'] !== '' ? $settings['connection'] : null;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function table(array $settings): string
    {
        return is_string($settings['table'] ?? null) && $settings['table'] !== '' ? $settings['table'] : 'jobs';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function key(?string $database, string $table, mixed $id): string
    {
        return self::KEY.($database ?? '').'|'.$table.':'.(is_scalar($id) ? (string) $id : '');
    }
}
