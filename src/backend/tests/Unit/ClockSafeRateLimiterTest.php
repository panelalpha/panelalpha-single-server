<?php

namespace Tests\Unit;

use App\Support\ClockSafeRateLimiter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Tests\TestCase;

/**
 * Rate-limit windows written while the server clock ran ahead, and the ones a
 * steady clock writes.
 */
final class ClockSafeRateLimiterTest extends TestCase
{
    private Repository $cache;

    private ClockSafeRateLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new Repository(new ArrayStore);
        $this->limiter = new ClockSafeRateLimiter($this->cache);
    }

    public function test_it_is_the_limiter_the_panel_resolves(): void
    {
        $this->assertInstanceOf(ClockSafeRateLimiter::class, app(RateLimiter::class));
    }

    public function test_a_steady_clock_keeps_every_window_up_to_a_day(): void
    {
        foreach ([60 => 'minute', 3600 => 'hour', 86400 => 'day'] as $decay => $key) {
            for ($i = 0; $i < 5; $i++) {
                $this->limiter->hit($key, $decay);
            }

            $this->travel(1)->seconds();
            $this->assertTrue($this->limiter->tooManyAttempts($key, 5), $key);
            $this->assertSame(5, $this->limiter->attempts($key), $key);
            $this->assertEqualsWithDelta($decay - 1, $this->limiter->availableIn($key), 1, $key);
        }
    }

    public function test_a_window_counted_while_the_clock_ran_days_ahead_is_dropped_once_it_is_corrected(): void
    {
        $this->travel(3)->days();
        for ($i = 0; $i < 5; $i++) {
            $this->limiter->hit('login', 60);
        }
        $this->assertTrue($this->limiter->tooManyAttempts('login', 5));

        $this->travelBack();

        $this->assertFalse($this->limiter->tooManyAttempts('login', 5));
        $this->assertSame(0, $this->limiter->attempts('login'));
        $this->assertSame(0, $this->limiter->availableIn('login'));
        $this->limiter->hit('login', 60);
        $this->assertSame(1, $this->limiter->attempts('login'));
    }

    public function test_a_window_stored_without_its_length_is_bounded_by_a_day(): void
    {
        // As Laravel's own limiter wrote it before this one took over.
        $plain = new RateLimiter($this->cache);
        $this->travel(3)->days();
        for ($i = 0; $i < 5; $i++) {
            $plain->hit('before-update', 60);
            $plain->hit('steady', 60);
        }
        $this->travelBack();
        $this->assertGreaterThan(86400, $plain->availableIn('before-update'));

        $this->assertFalse($this->limiter->tooManyAttempts('before-update', 5));
        $this->assertSame(0, $this->limiter->availableIn('before-update'));

        $this->travel(3)->days();
        $this->assertTrue($this->limiter->tooManyAttempts('steady', 5));
    }
}
