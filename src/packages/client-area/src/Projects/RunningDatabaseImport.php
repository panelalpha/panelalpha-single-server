<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;

/**
 * Remembers a WordPress database import while it runs. The Engine runs it
 * inside the request and records no task, so a database backup asked for
 * meanwhile waits behind its table locks until the panel's own timeout, answers
 * "try again" and is made all the same. The panel refuses it up front instead.
 */
final class RunningDatabaseImport
{
    /** Over the 570 s the Engine lets one request run. */
    private const int TTL_SECONDS = 600;

    /**
     * An import the panel stopped waiting for still runs on the Engine, so its mark stays until it expires.
     *
     * @template T
     *
     * @param  callable(): T  $import
     * @return T
     */
    public static function during(int $applicationId, callable $import): mixed
    {
        $mark = Str::random();
        Cache::put(self::key($applicationId), $mark, self::TTL_SECONDS);
        $stillRunning = false;

        try {
            return $import();
        } catch (EngineUnavailableException $e) {
            $stillRunning = true;
            throw $e;
        } finally {
            if (! $stillRunning && Cache::get(self::key($applicationId)) === $mark) {
                Cache::forget(self::key($applicationId));
            }
        }
    }

    public static function running(int $applicationId): bool
    {
        return Cache::has(self::key($applicationId));
    }

    private static function key(int $applicationId): string
    {
        return 'client-area:wordpress-database-import:'.$applicationId;
    }
}
