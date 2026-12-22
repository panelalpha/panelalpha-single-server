<?php

namespace App\Console\Commands;

use App\Support\QueueJobOwners;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A job running when the container stopped stays reserved until the
 * connection's `retry_after` (up to an hour, config/queue.php), so its task
 * would hang "in progress" that long.
 *
 * The entrypoint runs this before any worker starts, so every reservation left
 * is stale. Each row is released as if `retry_after` had passed: a job with no
 * tries left fails through `failed()`, the others run again at once.
 *
 * With `--orphaned` (every minute, routes/console.php) only the reservations
 * of a worker that died while the container runs are released
 * ({@see QueueJobOwners}).
 */
class QueueReleaseReservedCommand extends Command
{
    protected $signature = 'queue:release-reserved {--orphaned : Only the jobs whose worker process is gone}';

    protected $description = 'Hand the jobs a stopped worker had reserved back to their queues (container start, or --orphaned for dead workers)';

    public function handle(): int
    {
        $orphaned = (bool) $this->option('orphaned');
        $released = 0;
        foreach (self::tables() as [$connection, $table]) {
            $released += $orphaned
                ? self::releaseOrphaned($connection, $table)
                : self::releaseAll($connection, $table);
        }

        $this->info("Released {$released} reserved queue job(s).");

        return self::SUCCESS;
    }

    private static function releaseAll(?string $connection, string $table): int
    {
        return DB::connection($connection)->table($table)
            ->whereNotNull('reserved_at')
            ->update(['reserved_at' => null]);
    }

    private static function releaseOrphaned(?string $connection, string $table): int
    {
        $released = 0;
        $rows = DB::connection($connection)->table($table)
            ->whereNotNull('reserved_at')
            ->get(['id', 'queue', 'reserved_at', 'attempts']);
        foreach ($rows as $row) {
            if (QueueJobOwners::gone($connection, $table, $row) && self::releaseReservation($connection, $table, $row)) {
                $released++;
                Log::warning('A queue worker died while running a job; the job was handed back to its queue.', [
                    'job_id' => $row->id,
                    'queue' => $row->queue,
                    'attempts' => $row->attempts,
                ]);
            }
        }

        return $released;
    }

    /** Only the reservation that was read: another worker may have taken the job since. */
    private static function releaseReservation(?string $connection, string $table, \stdClass $row): bool
    {
        return DB::connection($connection)->table($table)
            ->where('id', $row->id)
            ->where('reserved_at', $row->reserved_at)
            ->where('attempts', $row->attempts)
            ->update(['reserved_at' => null]) > 0;
    }

    /**
     * The tables of the database queue connections, each once: the three
     * worker connections share `jobs`.
     *
     * @return list<array{string|null, string}>
     */
    private static function tables(): array
    {
        $tables = [];
        foreach ((array) config('queue.connections', []) as $settings) {
            if (! is_array($settings) || ($settings['driver'] ?? null) !== 'database') {
                continue;
            }
            /** @var array<string, mixed> $settings */
            $connection = QueueJobOwners::database($settings);
            $table = QueueJobOwners::table($settings);
            $tables[($connection ?? '').'|'.$table] = [$connection, $table];
        }

        return array_values($tables);
    }
}
