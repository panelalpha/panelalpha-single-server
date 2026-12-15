<?php

namespace PanelAlpha\ClientArea\Console;

use Illuminate\Console\Command;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\PerformanceScoreBackfill;

/**
 * Queue the loading-speed measurement (the Lighthouse desktop and mobile
 * scores, with a fresh thumbnail) of the projects, as the old panel's
 * `applications:cache-pagespeed` did. `--missing-only` takes the projects
 * without scores; the daily schedule runs it with `--limit`
 * ({@see PerformanceScoreBackfill::DAILY_LIMIT}).
 */
final class CachePageSpeedCommand extends Command
{
    public const string NAME = 'client-area:cache-pagespeed';

    protected $signature = self::NAME.'
                            {--missing-only : Only the active projects without stored scores}
                            {--limit= : Queue at most this many projects}';

    protected $description = 'Queue the Lighthouse loading-speed measurement of the projects';

    public function handle(PerformanceScoreBackfill $backfill): int
    {
        $limit = null;
        $limitOption = Payload::string($this->option('limit'));
        if ($limitOption !== '') {
            if (! ctype_digit($limitOption) || (int) $limitOption < 1) {
                $this->error('--limit must be a positive number.');

                return self::FAILURE;
            }
            $limit = (int) $limitOption;
        }

        $ids = $backfill->queue((bool) $this->option('missing-only'), $limit);
        if ($ids === []) {
            $this->info('No projects to measure.');

            return self::SUCCESS;
        }

        foreach ($ids as $id) {
            $this->line("Queued the loading-speed measurement of project #{$id}.");
        }

        return self::SUCCESS;
    }
}
