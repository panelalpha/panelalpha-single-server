<?php

namespace PanelAlpha\ClientArea\Sync;

use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Jobs\Application\RetryProjectThumbnailJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\EngineHealth;

/**
 * Takes the thumbnail of projects that still have none, every five minutes
 * ({@see RetryProjectThumbnailJob}): a deploy whose screenshot failed, a site
 * that was not up yet, a mirrored or imported project. A project has a
 * thumbnail when `screenshot_time` is set: the Client Area shows a picture
 * only then, and {@see \PanelAlpha\ClientArea\Projects\ScreenshotService::refresh()}
 * sets it right after storing the picture.
 *
 * The same projects as the daily score backfill ({@see PerformanceScoreBackfill}):
 * active, with a domain, not the panel's own project, a panel or a template
 * copy, not being replaced. A project is skipped while its Engine's circuit
 * breaker is open, and while a screenshot of it waits or runs (a deploy's, a
 * user's refresh or an earlier retry: their unique locks). Each project waits
 * longer after every failed attempt ({@see BACKOFF_MINUTES}), so a site that
 * is down or serves no page (a worker-only container) is tried once a day at
 * most. The attempts are kept in the cache per project, not in a column: a
 * lost entry only starts the backoff again.
 *
 * The long queue has one worker, which installs and copies share: a run
 * queues at most {@see LIMIT} retries, and none while earlier ones still wait
 * or run.
 */
final class ThumbnailRetry
{
    /**
     * Retries queued or running at once: two thumbnail runs of at most
     * {@see \PanelAlpha\ClientArea\Projects\ScreenshotService::REFRESH_TIMEOUT_SECONDS}
     * (2 min) each keep the long queue's worker busy 4 min of every 5 at most.
     */
    public const int LIMIT = 2;

    /**
     * Minutes from the n-th failed attempt to the next one; the last is the
     * cap. A site that was briefly down gets its thumbnail within the hour, one
     * that stays down costs one Lighthouse run a day.
     *
     * @var list<int>
     */
    public const array BACKOFF_MINUTES = [5, 15, 60, 360, 1440];

    /**
     * How long a project's attempts are kept: a week of daily attempts. An
     * entry that expires starts the backoff again, a few extra runs a week.
     */
    public const int STATE_TTL_SECONDS = 7 * 86400;

    /** The scheduled task's name (its overlap mutex is derived from it). */
    public const string SCHEDULE_NAME = 'retry-missing-thumbnails';

    /** The projects queued by earlier runs, for the in-flight count. */
    private const string QUEUED_KEY = 'client-area:thumbnail-retry:queued';

    public function __construct(private readonly EngineHealth $health) {}

    /**
     * Queue the due projects, the longest due first, and return their ids.
     *
     * @return list<int>
     */
    public function queue(): array
    {
        $earlier = Payload::ints(Cache::get(self::QUEUED_KEY));
        $inFlight = array_values(array_filter($earlier, static fn (int $id): bool => self::locked(new RetryProjectThumbnailJob($id))));

        $queued = [];
        $slots = self::LIMIT - count($inFlight);
        if ($slots > 0) {
            $now = now()->getTimestamp();
            foreach ($this->due($now) as [$id, $engineId]) {
                if (count($queued) >= $slots) {
                    break;
                }
                if (in_array($id, $inFlight, true) || $this->health->isDown($engineId) || self::busy($id)) {
                    continue;
                }

                $this->attempted($id, $now);
                RetryProjectThumbnailJob::dispatch($id);
                $queued[] = $id;
            }
        }

        $waiting = [...$inFlight, ...$queued];
        if ($waiting !== $earlier) {
            Cache::put(self::QUEUED_KEY, $waiting, RetryProjectThumbnailJob::UNIQUE_FOR_SECONDS);
        }

        return $queued;
    }

    /**
     * An attempt that failed: the next one after the backoff of its number,
     * counted from now (the job may have waited in the queue).
     */
    public function failed(int $applicationId): void
    {
        $attempts = max(1, $this->state($applicationId)['attempts']);
        $this->put($applicationId, $attempts, now()->getTimestamp() + self::backoffSeconds($attempts));
    }

    /** The project has its thumbnail: no more attempts. */
    public function forget(int $applicationId): void
    {
        Cache::forget(self::key($applicationId));
    }

    /**
     * The project's attempts so far and when the next one is due (0: now).
     *
     * @return array{attempts: int, due: int}
     */
    public function state(int $applicationId): array
    {
        return self::stateOf(Cache::get(self::key($applicationId)));
    }

    /** Seconds from the `$attempts`-th failed attempt to the next one. */
    public static function backoffSeconds(int $attempts): int
    {
        $step = min(max($attempts, 1), count(self::BACKOFF_MINUTES)) - 1;

        return self::BACKOFF_MINUTES[$step] * 60;
    }

    /**
     * The projects without a thumbnail whose next attempt is due, the longest
     * due first (never tried before ever tried), then by id.
     *
     * @return list<array{int, int}> [application id, engine id]
     */
    private function due(int $now): array
    {
        $candidates = [];
        $query = Application::query()
            ->excludingSelf()
            ->where('status', 'active')
            ->whereNotNull('domain')
            ->where('domain', '!=', '')
            ->whereNull('replacing_at')
            ->where('screenshot_time', 0);
        foreach ($query->pluck('engine_id', 'id') as $id => $engineId) {
            $candidates[(int) $id] = Payload::int($engineId) ?? 0;
        }
        if ($candidates === []) {
            return [];
        }

        $keys = array_map(self::key(...), array_keys($candidates));
        $states = Cache::many($keys);

        $due = [];
        foreach ($candidates as $id => $engineId) {
            $at = self::stateOf($states[self::key($id)] ?? null)['due'];
            if ($at <= $now) {
                $due[] = [$at, $id, $engineId];
            }
        }
        usort($due, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $row): array => [$row[1], $row[2]], $due);
    }

    /**
     * Record an attempt as it is queued. The job sets the next one again when
     * it fails ({@see failed()}); this one holds if the job is lost.
     */
    private function attempted(int $applicationId, int $now): void
    {
        $attempts = $this->state($applicationId)['attempts'] + 1;
        $this->put($applicationId, $attempts, $now + self::backoffSeconds($attempts));
    }

    private function put(int $applicationId, int $attempts, int $due): void
    {
        Cache::put(self::key($applicationId), ['attempts' => $attempts, 'due' => $due], self::STATE_TTL_SECONDS);
    }

    /**
     * A screenshot of the project waits or runs: a deploy's, a user's
     * refresh, or a retry.
     */
    private static function busy(int $applicationId): bool
    {
        return self::locked(new RefreshProjectScreenshotJob($applicationId))
            || self::locked(new RefreshProjectScreenshotJob($applicationId, thumbnailOnly: true))
            || self::locked(new RetryProjectThumbnailJob($applicationId));
    }

    /**
     * Whether the job's unique lock is held, read without taking it: taking
     * it, even for a moment, could drop a deploy's or a user's dispatch.
     */
    private static function locked(object $job): bool
    {
        $lock = Cache::lock(UniqueLock::getKey($job));

        return $lock instanceof Lock && $lock->isLocked();
    }

    /**
     * @return array{attempts: int, due: int}
     */
    private static function stateOf(mixed $value): array
    {
        $state = Payload::object($value);

        return [
            'attempts' => max(0, Payload::int($state['attempts'] ?? null) ?? 0),
            'due' => max(0, Payload::int($state['due'] ?? null) ?? 0),
        ];
    }

    private static function key(int $applicationId): string
    {
        return 'client-area:thumbnail-retry:'.$applicationId;
    }
}
