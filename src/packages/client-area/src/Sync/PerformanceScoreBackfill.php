<?php

namespace PanelAlpha\ClientArea\Sync;

use Illuminate\Database\Eloquent\Builder;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Queues the loading-speed measurement ({@see RefreshProjectScreenshotJob})
 * of projects that a deploy has not measured: projects from before the
 * panel stored scores, mirrored or imported ones, and ones whose
 * measurement failed. The old panel had the same command
 * (`applications:cache-pagespeed --missing-only`, the projects without
 * cached PageSpeed data). The daily schedule runs it with a limit, so a
 * panel with many unmeasured projects catches up over a few days without
 * flooding the Engines' Lighthouse.
 *
 * Only active projects with a domain are measured; the panel's own project,
 * projects that run a panel and template copies are skipped
 * ({@see Application::scopeExcludingSelf()}), as is a project being replaced.
 */
final class PerformanceScoreBackfill
{
    /**
     * How many projects the daily run queues.
     */
    public const int DAILY_LIMIT = 10;

    /**
     * Seconds between two queued measurements: one job's run
     * ({@see RefreshProjectScreenshotJob::$timeout}). The long worker, the
     * only one, takes the `screenshots` queue after `long`, so a WordPress
     * install queued during the backfill waits for the measurement already
     * running at most.
     */
    public const int SPACING_SECONDS = 300;

    /**
     * Queue the measurements and return the ids of the projects queued.
     *
     * `$missingOnly` picks the projects without a desktop or a mobile score,
     * in random order: a site that stays down cannot keep the others out of
     * a limited run. Its measurement is quiet (the next run tries again).
     * Without it every project is measured again, in id order, and a failure
     * is reported as after a deploy.
     *
     * @return list<int>
     */
    public function queue(bool $missingOnly, ?int $limit = null): array
    {
        $query = Application::query()
            ->excludingSelf()
            ->where('status', 'active')
            ->whereNotNull('domain')
            ->where('domain', '!=', '')
            ->whereNull('replacing_at');

        if ($missingOnly) {
            $query->where(static fn (Builder $q): Builder => $q
                ->whereNull('performance_score->desktop')
                ->orWhereNull('performance_score->mobile'))
                ->inRandomOrder();
        } else {
            $query->orderBy('id');
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        $ids = [];
        foreach ($query->pluck('id') as $id) {
            $ids[] = (int) Payload::int($id);
        }

        foreach ($ids as $position => $id) {
            RefreshProjectScreenshotJob::dispatch($id, quiet: $missingOnly)
                ->delay(RefreshProjectScreenshotJob::DELAY_SECONDS + $position * self::SPACING_SECONDS);
        }

        return $ids;
    }
}
