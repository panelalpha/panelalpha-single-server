<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Where a project's "Refresh thumbnail" stands, for the Client Area to poll
 * while the queued refresh runs
 * ({@see \PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob}
 * with `thumbnailOnly`): `pending` from the request until the job ends, then
 * `done` or `failed`. One cache entry per project, kept {@see TTL_SECONDS}.
 *
 * Without an entry (no refresh asked for, or it expired) the answer is
 * `done`: nothing is waiting, and `screenshot_time` is the stored picture's.
 */
final class ThumbnailRefreshStatus
{
    public const string PENDING = 'pending';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /** The old refresh's 422 message: the Engine's error never reaches the user. */
    public const string UNAVAILABLE = 'The screenshot is currently unavailable.';

    /**
     * How long a state is kept: longer than the job may wait behind others
     * on the long queue, which has one worker.
     */
    public const int TTL_SECONDS = 3600;

    public static function pending(int $applicationId): void
    {
        self::put($applicationId, self::PENDING);
    }

    public static function done(int $applicationId): void
    {
        self::put($applicationId, self::DONE);
    }

    public static function failed(int $applicationId): void
    {
        self::put($applicationId, self::FAILED);
    }

    public static function forget(int $applicationId): void
    {
        Cache::forget(self::key($applicationId));
    }

    /**
     * The answer of the refresh and of its status route: the state, the
     * stored picture's timestamp (the CA's `screenshot.jpg?time=`), and for
     * a failure the message to show.
     *
     * @return array{status: string, screenshot_time: int, message?: string}
     */
    public static function of(Application $application): array
    {
        $status = Payload::nullableString(Cache::get(self::key((int) $application->id)));
        if (! in_array($status, [self::PENDING, self::FAILED], true)) {
            $status = self::DONE;
        }
        $answer = ['status' => $status, 'screenshot_time' => $application->screenshotTime()];
        if ($status === self::FAILED) {
            $answer['message'] = self::UNAVAILABLE;
        }

        return $answer;
    }

    private static function put(int $applicationId, string $status): void
    {
        Cache::put(self::key($applicationId), $status, self::TTL_SECONDS);
    }

    private static function key(int $applicationId): string
    {
        return 'client-area:project-thumbnail-refresh:'.$applicationId;
    }
}
