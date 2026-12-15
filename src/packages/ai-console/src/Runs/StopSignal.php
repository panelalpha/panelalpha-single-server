<?php

namespace PanelAlpha\AiConsole\Runs;

use Illuminate\Support\Facades\Cache;

/**
 * The user's Stop for a running turn, kept in the cache the queue worker and
 * the web request share. The turn checks it before each model step
 * (laravel/ai's `Stop` middleware) and between streamed events.
 */
final class StopSignal
{
    private const TTL_SECONDS = 3600;

    public static function request(string $invocationId): void
    {
        Cache::put(self::key($invocationId), true, self::TTL_SECONDS);
    }

    public static function requested(string $invocationId): bool
    {
        return Cache::get(self::key($invocationId)) === true;
    }

    public static function clear(string $invocationId): void
    {
        Cache::forget(self::key($invocationId));
    }

    private static function key(string $invocationId): string
    {
        return 'ai-console:stop:'.$invocationId;
    }
}
