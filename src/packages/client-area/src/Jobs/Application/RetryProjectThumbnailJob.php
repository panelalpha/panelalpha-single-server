<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Sync\ThumbnailRetry;

/**
 * One more try at the thumbnail of a project that has none, queued by
 * {@see ThumbnailRetry} every five minutes: the thumbnail alone (no scores)
 * on the `screenshots` queue, as {@see RefreshProjectScreenshotJob} takes it.
 *
 * Quiet: an Engine failure is expected (the site is down or serves no page)
 * and only moves the next attempt further out. It leaves the user's
 * "Refresh thumbnail" status alone ({@see \PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus}):
 * the user did not ask for it, and its own lock keeps it apart from a
 * user's refresh.
 */
final class RetryProjectThumbnailJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * How long the lock lasts: longer than the job may wait behind others for
     * the long worker, the only one, which takes `screenshots` last. While it is held the project is
     * not queued again and the retry counts against {@see ThumbnailRetry::LIMIT}.
     */
    public const int UNIQUE_FOR_SECONDS = 3600;

    /** A panel update stops the long worker, and a run it cut off is taken again. */
    public int $tries = 2;

    public int $maxExceptions = 1;

    /**
     * One Lighthouse run ({@see ScreenshotService::REFRESH_TIMEOUT_SECONDS})
     * with room for storing the picture.
     */
    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public int $uniqueFor = self::UNIQUE_FOR_SECONDS;

    public function __construct(public readonly int $applicationId)
    {
        $this->onQueue(RefreshProjectScreenshotJob::QUEUE);
        $this->onConnection('database-long');
    }

    public function uniqueId(): string
    {
        return 'client-area:project-thumbnail-retry:'.$this->applicationId;
    }

    public function handle(ScreenshotService $screenshots, ThumbnailRetry $retry): void
    {
        $application = Application::query()->find($this->applicationId);

        // Gone, or a deploy or a user's refresh took the thumbnail while this
        // one waited: nothing to retry.
        if ($application === null || $application->screenshotTime() > 0) {
            $retry->forget($this->applicationId);

            return;
        }

        $screenshots->refresh($application, quiet: true)
            ? $retry->forget($this->applicationId)
            : $retry->failed($this->applicationId);
    }

    /** A run that died (a timeout, a storage error) is a failed attempt. */
    public function failed(?\Throwable $exception): void
    {
        app(ThumbnailRetry::class)->failed($this->applicationId);
    }
}
