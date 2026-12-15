<?php

namespace PanelAlpha\ClientArea\Jobs;

/**
 * What the jobs that follow an Engine task share. Each dispatch polls once
 * and re-dispatches itself: after the job's own poll interval while the
 * Engine answers, and backing off 3, 6, 12 … up to 60 s while it does not,
 * so an Engine that is down is not asked every few seconds.
 */
final class EnginePoll
{
    public const BACKOFF_BASE_SECONDS = 3;

    public const BACKOFF_MAX_SECONDS = 60;

    /**
     * @param  int  $hiccupAttempt  consecutive polls the Engine did not answer (0: the last one was answered)
     */
    public static function delay(int $hiccupAttempt, int $pollSeconds): int
    {
        if ($hiccupAttempt === 0) {
            return $pollSeconds;
        }

        // The exponent stops at 5 (3 s * 32 = 96 s, past the cap) so the shift never overflows.
        return min(self::BACKOFF_BASE_SECONDS << min($hiccupAttempt - 1, 5), self::BACKOFF_MAX_SECONDS);
    }
}
