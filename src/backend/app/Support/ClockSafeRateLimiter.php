<?php

namespace App\Support;

use Illuminate\Cache\RateLimiter;

/**
 * Laravel's rate limiter, safe against a server clock that moved back.
 *
 * The limiter keeps the end of a window as an absolute time (`<key>:timer`)
 * and the cache expires both the timer and the counter by the wall clock. Hits
 * counted while the clock was days ahead therefore stay "in the future" once
 * the clock is corrected: the counter is never reset and the 429 names a wait
 * of days. A window cannot end later than its own length from now, so a timer
 * further away than that was written on another clock and is dropped with its
 * counter. The length is kept beside the timer (`<key>:decay`) because a check
 * (`tooManyAttempts()`) is not told it.
 */
final class ClockSafeRateLimiter extends RateLimiter
{
    /**
     * The longest window the panel's limiters use (`Limit::perDay`): the bound
     * for a timer stored without its length, e.g. by Laravel's own limiter
     * before an update, which can lock a login for the days the clock ran
     * ahead.
     */
    private const int LONGEST_WINDOW = 86400;

    /**
     * @param  string  $key
     * @param  int  $decaySeconds
     * @param  int  $amount
     * @return int
     */
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $this->cache->add($this->cleanRateLimiterKey($key).':decay', (int) $decaySeconds, $decaySeconds);

        return parent::increment($key, $decaySeconds, $amount);
    }

    /**
     * @param  string  $key
     * @return mixed
     */
    public function attempts($key)
    {
        $this->forgetWindowFromAnotherClock($key);

        return parent::attempts($key);
    }

    /**
     * @param  string  $key
     * @return int
     */
    public function availableIn($key)
    {
        $this->forgetWindowFromAnotherClock($key);

        return parent::availableIn($key);
    }

    /**
     * @param  string  $key
     * @return void
     */
    public function clear($key)
    {
        parent::clear($key);

        $this->cache->forget($this->cleanRateLimiterKey($key).':decay');
    }

    private function forgetWindowFromAnotherClock(string $key): void
    {
        // The parent cleans the key itself; cleaning twice is not the same key.
        $clean = $this->cleanRateLimiterKey($key);
        $stored = $this->cache->many([$clean.':timer', $clean.':decay']);
        $timer = $stored[$clean.':timer'] ?? null;
        $decay = $stored[$clean.':decay'] ?? null;
        if (! is_numeric($timer)) {
            return;
        }
        $decay = is_numeric($decay) ? (int) $decay : self::LONGEST_WINDOW;

        if ((int) $timer - $this->currentTime() > $decay) {
            $this->clear($key);
        }
    }
}
