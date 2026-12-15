<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;

/**
 * A project whose delete is under way: marked for the time of the Engine's
 * synchronous teardown too, because an install still running fails during it
 * ("Project not found") before the delete answers.
 *
 * A project whose delete the user asked for and the panel deferred: the Engine
 * answered busy (409), the Client Area got its 202 and `DeleteProjectJob`
 * finishes the delete once the project is idle. Often the project is busy
 * because its install is still running, and the delete then ends that install:
 * its "Installation of X failed" is no news to the user who deleted it, so
 * `SendApplicationNotification` drops it while the delete is pending.
 *
 * The mark is kept after the delete went through (a watcher that still holds
 * the project ends a little later) and expires on its own; a delete the
 * Engine refused for good or that ran out of time lifts it at once, because
 * the project stays.
 */
final class PendingProjectDelete
{
    private const KEY = 'client-area.project-delete-pending.';

    /** The job's own cap plus room for its last poll and a late watcher. */
    public const TTL_SECONDS = DeleteProjectJob::WALL_CLOCK_SECONDS + 600;

    public static function mark(int $applicationId): void
    {
        Cache::put(self::KEY.$applicationId, true, self::TTL_SECONDS);
    }

    public static function forget(int $applicationId): void
    {
        Cache::forget(self::KEY.$applicationId);
    }

    public static function pending(int $applicationId): bool
    {
        return Cache::has(self::KEY.$applicationId);
    }
}
