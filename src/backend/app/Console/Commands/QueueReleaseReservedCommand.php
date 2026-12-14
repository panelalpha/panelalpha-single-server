<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A job running when the container stopped stays reserved until the
 * connection's `retry_after` (up to an hour, config/queue.php), so its task
 * would hang "in progress" that long.
 *
 * The entrypoint runs this before any worker starts, so every reservation left
 * is stale. Each row is released as if `retry_after` had passed: a job with no
 * tries left fails through `failed()`, the others run again at once.
 */
class QueueReleaseReservedCommand extends Command
{
    protected $signature = 'queue:release-reserved';

    protected $description = 'Hand the jobs a stopped worker had reserved back to their queues (container start only)';

    public function handle(): int
    {
        $released = 0;
        foreach (self::tables() as [$connection, $table]) {
            $released += DB::connection($connection)->table($table)
                ->whereNotNull('reserved_at')
                ->update(['reserved_at' => null]);
        }

        $this->info("Released {$released} reserved queue job(s).");

        return self::SUCCESS;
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
            $connection = is_string($settings['connection'] ?? null) && $settings['connection'] !== '' ? $settings['connection'] : null;
            $table = is_string($settings['table'] ?? null) && $settings['table'] !== '' ? $settings['table'] : 'jobs';
            $tables[($connection ?? '').'|'.$table] = [$connection, $table];
        }

        return array_values($tables);
    }
}
