<?php

namespace PanelAlpha\EngineClient;

use Illuminate\Support\Facades\Cache;

/**
 * Per-Engine circuit breaker (the Engine-down policy for every fan-out).
 *
 * `EngineClient` opens it on a connect failure and closes it once the Engine
 * answers 2xx/4xx again; it also expires after {@see OPEN_SECONDS} so a recovered
 * Engine is retried without a restart. Fan-out schedulers skip the ids of a down
 * Engine and per-id jobs `release()` with backoff, so one unreachable Engine
 * costs one probe, not one doomed call per project.
 */
final class EngineHealth
{
    /** A connection error suppresses new calls for this long. */
    public const OPEN_SECONDS = 300;

    /**
     * After the Engine refused a token (401), the token is sent again once in
     * this long. The Engine bans an address after 5 refused calls in 10
     * minutes, so one call per 10 minutes keeps the panel well under it.
     */
    public const TOKEN_RETRY_SECONDS = 600;

    public function isDown(int $engineId): bool
    {
        $openedAt = Cache::get($this->key($engineId));

        if (! is_numeric($openedAt)) {
            return false;
        }

        if (now()->getTimestamp() - (int) $openedAt >= self::OPEN_SECONDS) {
            Cache::forget($this->key($engineId));

            return false;
        }

        return true;
    }

    public function open(int $engineId): void
    {
        Cache::forever($this->key($engineId), now()->getTimestamp());
    }

    public function close(int $engineId): void
    {
        // Nothing is open after the usual request: skip the cache write.
        foreach ([$this->key($engineId), $this->noAnswerKey($engineId)] as $key) {
            if (Cache::has($key)) {
                Cache::forget($key);
            }
        }
    }

    /**
     * The Engine gave no answer: a connection error of any kind, a read
     * timeout included (which does not open the breaker). It never holds a
     * call back; it tells people that what the panel shows of the Engine's
     * projects may be out of date, until the Engine answers again
     * ({@see close()}) or for {@see OPEN_SECONDS}.
     */
    public function noAnswer(int $engineId): void
    {
        Cache::put($this->noAnswerKey($engineId), now()->getTimestamp(), self::OPEN_SECONDS);
    }

    /** False while the breaker is open or the Engine's last call got no answer. */
    public function isAnswering(int $engineId): bool
    {
        return ! $this->isDown($engineId) && ! Cache::has($this->noAnswerKey($engineId));
    }

    /**
     * The Engine's message of its last refusal of this connection's token,
     * while the call is not to be sent ({@see TOKEN_RETRY_SECONDS}); null when
     * the call may go out. Once the wait is over, one caller of all the
     * workers gets null and tries the token again.
     */
    public function heldRefusal(EngineConnection $connection): ?string
    {
        $refusal = Cache::get($this->refusalKey($connection));
        if (! is_string($refusal)) {
            return null;
        }

        return Cache::add($this->retryKey($connection), true, self::TOKEN_RETRY_SECONDS) ? null : $refusal;
    }

    /** Whether the Engine refused this connection's token and has not accepted it since. */
    public function refusesToken(EngineConnection $connection): bool
    {
        return Cache::has($this->refusalKey($connection));
    }

    /**
     * Remember what the Engine answered the connection's token: a 401 holds
     * it back, any other answer ends a hold.
     */
    public function tokenAnswered(EngineConnection $connection, int $status, ?string $message): void
    {
        if ($status === 401) {
            Cache::put($this->refusalKey($connection), $message ?? '', now()->addDay());
            Cache::put($this->retryKey($connection), true, self::TOKEN_RETRY_SECONDS);

            return;
        }

        if (Cache::has($this->refusalKey($connection))) {
            Cache::forget($this->refusalKey($connection));
            Cache::forget($this->retryKey($connection));
        }
    }

    private function key(int $engineId): string
    {
        return 'user-application:engine:'.$engineId.':unavailable-since';
    }

    private function noAnswerKey(int $engineId): string
    {
        return 'user-application:engine:'.$engineId.':no-answer-since';
    }

    /** Per address and token, never the token itself: a new token is tried at once. */
    private function refusalKey(EngineConnection $connection): string
    {
        return 'engine-client:token-refused:'.sha1(rtrim($connection->url, '/')."\n".$connection->token);
    }

    private function retryKey(EngineConnection $connection): string
    {
        return $this->refusalKey($connection).':retry';
    }
}
