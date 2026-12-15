<?php

namespace App\Support;

use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Queue;

/**
 * The queue workers run with `--tries=1`, so a mail or notification whose one try fails (a full disk, a mail server
 * that does not answer) would be lost. Queued notifications and mailables are tried again over about an hour, unless
 * they name their own tries or deadline; a backoff of their own is kept. A broadcast alone keeps the broadcast
 * worker's quick retries. Other jobs keep the worker's single try: running them twice is not safe.
 */
final class NotificationRetries
{
    public const int TRIES = 5;

    /** @var list<int> seconds before each retry */
    public const array BACKOFF = [60, 300, 900, 1800];

    public static function register(): void
    {
        Queue::createPayloadUsing(static fn (?string $connection, ?string $queue, array $payload): array => self::retries($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function retries(array $payload): array
    {
        $data = $payload['data'] ?? null;
        $job = is_array($data) ? ($data['command'] ?? null) : null;
        if (! $job instanceof SendQueuedNotifications && ! $job instanceof SendQueuedMailable) {
            return [];
        }
        if ($job instanceof SendQueuedNotifications && $job->channels === ['broadcast']) {
            return [];
        }
        if (($payload['maxTries'] ?? null) !== null || ($payload['retryUntil'] ?? null) !== null) {
            return [];
        }

        return [
            'maxTries' => self::TRIES,
            'backoff' => ($payload['backoff'] ?? null) ?? implode(',', self::BACKOFF),
        ];
    }
}
