<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;

/**
 * Reads a WordPress project's core version, available core updates and plugin
 * list from the Engine into the cache the project answer reads
 * ({@see ProjectWordPressDetails}). The project page dispatches it when the
 * cache is empty or stale, so the request itself never calls the Engine.
 * Carries the id only; one per project at a time. A staging whose copy
 * still runs or failed is skipped ({@see nothingToRead()}).
 */
final class RefreshProjectWordPressJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * The sync worker's last queue (`sync,refresh`), never the `default`
     * worker's: a burst of page refreshes never holds up a quick job a user
     * waits for, such as a plan's limits.
     */
    public const QUEUE = 'refresh';

    public int $tries = 1;

    public int $timeout = 90;

    /** A lost job row must not keep the card empty for long. */
    public int $uniqueFor = 120;

    public function __construct(public readonly int $applicationId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'client-area:project-wordpress:'.$this->applicationId;
    }

    /**
     * A staging whose copy still runs or failed has no WordPress to read yet
     * (a control panel answers its WP-CLI with an error, which the admins
     * would get as a connection error), as its health check skips it. Its
     * watcher reads the facts once the copy is done ({@see WatchStagingJob}).
     */
    public static function nothingToRead(Application $application): bool
    {
        return $application->isStaging()
            && ($application->status === 'failed' || $application->stagingCreationPending());
    }

    public function handle(ProjectWordPressDetails $details): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null || self::nothingToRead($application)) {
            return;
        }

        $details->refresh($application);
    }
}
