<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchPushJob;

/**
 * Marks a project whose files and database are being replaced: a backup
 * restore runs on it, or a staging push (to live or to staging) targets it.
 *
 * The Engine refuses another backup, staging or delete call with its busy 409
 * while that runs, but does not lock the file manager or the WordPress tools,
 * whose writes would be silently replaced. The panel sets this mark before it
 * asks the Engine and the watcher ({@see WatchBackupTaskJob}, {@see WatchPushJob})
 * clears it; {@see \PanelAlpha\ClientArea\Http\Middleware\RefuseWhileProjectReplaced}
 * answers the busy 409 on those writes meanwhile.
 *
 * The TTL outlasts the watchers' wall-clock cap, so a mark whose watcher died
 * without clearing it still ends.
 *
 * A request that finds the mark already set (a push still runs) does not own
 * it: when the Engine refuses that request, the mark stays for the running
 * task's watcher to end.
 */
final class ProjectReplaceMark
{
    /** Over the watchers' one-hour cap. */
    public const int TTL_SECONDS = WatchBackupTaskJob::WALL_CLOCK_SECONDS + 600;

    public static function key(int $applicationId): string
    {
        return "user-application:replacing:{$applicationId}";
    }

    /**
     * Sets the mark; false when another restore or push already held it, so
     * the caller must leave it in place if its own call is refused. A restore
     * names its backup, so the list shows that row restoring until the mark ends.
     */
    public static function start(int $applicationId, ?int $backupId = null): bool
    {
        if (Cache::add(self::key($applicationId), $backupId ?? true, self::TTL_SECONDS)) {
            return true;
        }
        Cache::put(self::key($applicationId), Cache::get(self::key($applicationId), true), self::TTL_SECONDS);

        return false;
    }

    /** The backup a restore holding the mark restores, or null. */
    public static function restoring(int $applicationId): ?int
    {
        $value = Cache::get(self::key($applicationId));

        return is_int($value) ? $value : null;
    }

    public static function end(int $applicationId): void
    {
        Cache::forget(self::key($applicationId));
    }

    public static function running(int $applicationId): bool
    {
        return Cache::has(self::key($applicationId));
    }
}
