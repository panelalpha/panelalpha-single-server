<?php

namespace App\Support;

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\DatabaseJob;

/**
 * An in-place update runs the old and the new release on one database queue
 * for a minute or two. A job of a class only the new release has cannot be
 * unserialized by an old worker and would fail for good, so the old worker
 * hands it back, untried, for a worker that knows the class.
 */
final class JobOfANewerRelease
{
    /** Longer than both releases run side by side; after it the job fails as usual. */
    public const int WAIT_SECONDS = 600;

    /** Lets the old worker go on with the jobs it can run. */
    public const int RETRY_DELAY_SECONDS = 5;

    /** Wrappers whose display name is the class they unserialize. */
    private const array WRAPPERS = [
        CallQueuedListener::class,
        SendQueuedNotifications::class,
        SendQueuedMailable::class,
        BroadcastEvent::class,
    ];

    public static function handBack(JobProcessing $event): void
    {
        $job = $event->job;
        if (! $job instanceof DatabaseJob || $job->isDeleted() || $job->isReleased()) {
            return;
        }

        $payload = $job->payload();
        $missing = self::missingClass($payload);
        if ($missing === null) {
            return;
        }

        $createdAt = is_int($payload['createdAt'] ?? null) ? $payload['createdAt'] : null;
        if ($createdAt === null || time() - $createdAt > self::WAIT_SECONDS) {
            return;
        }

        $settings = (array) config('queue.connections.'.$event->connectionName, []);
        $table = is_string($settings['table'] ?? null) && $settings['table'] !== '' ? $settings['table'] : 'jobs';
        $queue = app('queue')->connection($event->connectionName);
        if (! $queue instanceof DatabaseQueue) {
            return;
        }
        $database = $queue->getDatabase();

        $database->transaction(static function () use ($database, $table, $job): void {
            $now = time();
            $database->table($table)->insert([
                'queue' => $job->getQueue(),
                // The pop counted an attempt this worker never made.
                'attempts' => max(0, $job->attempts() - 1),
                'reserved_at' => null,
                'available_at' => $now + self::RETRY_DELAY_SECONDS,
                'created_at' => $now,
                'payload' => $job->getRawBody(),
            ]);
            // Deleted, the worker skips it instead of failing it.
            $job->delete();
        });

        logger()->info('A queued job of a class this release does not have waits for a newer worker.', ['class' => $missing]);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private static function missingClass(array $payload): ?string
    {
        $data = $payload['data'] ?? null;
        $command = is_array($data) ? ($data['commandName'] ?? null) : null;
        if (! is_string($command) || $command === '') {
            return null;
        }
        if (! class_exists($command)) {
            return $command;
        }

        $inner = $payload['displayName'] ?? null;
        if (in_array($command, self::WRAPPERS, true) && is_string($inner) && $inner !== '' && ! class_exists($inner)) {
            return $inner;
        }

        return null;
    }
}
