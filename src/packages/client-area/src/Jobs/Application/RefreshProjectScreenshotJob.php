<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus;

/**
 * A project's screenshot taken again by the long worker on its own
 * `screenshots` queue, which that worker takes only when `long` is empty, so
 * a WordPress install, update, import or delete the user waits for never
 * queues behind measurements.
 *
 * After a deploy and for the daily backfill: the thumbnail and the
 * loading-speed scores, 30 s after the change. With `thumbnailOnly` (the
 * Client Area's "Refresh thumbnail"): the thumbnail alone, at once, and the
 * outcome in {@see ThumbnailRefreshStatus} for the Client Area to poll.
 */
final class RefreshProjectScreenshotJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'screenshots';

    public const DELAY_SECONDS = 30;

    /** A panel update stops the long worker, and a run it cut off is taken again. */
    public int $tries = 2;

    public int $maxExceptions = 1;

    /**
     * The desktop run and the mobile one
     * ({@see ScreenshotService::REFRESH_TIMEOUT_SECONDS} each) in a row, with
     * room for storing the picture. Below the long queue's worker timeout
     * (src/config/supervisord.conf `--timeout=1800`).
     */
    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /** Longer than one run ({@see $timeout}), so the lock outlives a running job. */
    public int $uniqueFor = 600;

    /**
     * The daily measurement of projects without scores
     * ({@see \PanelAlpha\ClientArea\Sync\PerformanceScoreBackfill}): an
     * Engine failure is left unreported, the next run tries again. A plain
     * property with its default, so an already queued job reads false.
     */
    public bool $quiet = false;

    /**
     * The thumbnail alone, as the user asked for it: no scores, no delay,
     * the outcome recorded for the Client Area. A plain property with its
     * default, as {@see $quiet}.
     */
    public bool $thumbnailOnly = false;

    public function __construct(public readonly int $applicationId, bool $quiet = false, bool $thumbnailOnly = false)
    {
        $this->quiet = $quiet;
        $this->thumbnailOnly = $thumbnailOnly;
        $this->onQueue(self::QUEUE);
        $this->onConnection('database-long');
        if (! $thumbnailOnly) {
            $this->delay(self::DELAY_SECONDS);
        }
    }

    /**
     * One of each kind per project: a second click while a refresh waits
     * queues nothing, and a refresh the user asks for is not dropped behind a
     * deploy's measurement.
     */
    public function uniqueId(): string
    {
        return ($this->thumbnailOnly ? 'client-area:project-thumbnail:' : 'client-area:project-screenshot:').$this->applicationId;
    }

    public function handle(ScreenshotService $screenshots): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            if ($this->thumbnailOnly) {
                ThumbnailRefreshStatus::forget($this->applicationId);
            }

            return;
        }

        if ($this->thumbnailOnly) {
            // The thumbnail alone: the scores stay as they are.
            $screenshots->refresh($application)
                ? ThumbnailRefreshStatus::done($this->applicationId)
                : ThumbnailRefreshStatus::failed($this->applicationId);

            return;
        }

        // After a deploy, and for a project the daily backfill found without
        // scores: the thumbnail and the loading-speed scores.
        $screenshots->refresh($application, measure: true, quiet: $this->quiet);
    }

    /** A refresh that died (a timeout, a storage error) is a failure the Client Area shows. */
    public function failed(?\Throwable $exception): void
    {
        if ($this->thumbnailOnly) {
            ThumbnailRefreshStatus::failed($this->applicationId);
        }
    }
}
