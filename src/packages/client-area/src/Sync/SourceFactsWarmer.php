<?php

namespace PanelAlpha\ClientArea\Sync;

use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectSourceJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectSourceDetails;
use PanelAlpha\ClientArea\Projects\StackDetector;

/**
 * The twin of {@see WordPressFactsWarmer} for deployed (git/files) projects:
 * after an engine sync it queues the source refresh of every project whose
 * facts are not cached, so the project lists show the stack on their first
 * load instead of waiting for a view to queue it.
 */
final class SourceFactsWarmer
{
    public function __construct(private readonly ProjectSourceDetails $details) {}

    public function queueMissing(int $engineId): void
    {
        Application::query()
            ->where('engine_id', $engineId)
            // `type` may be null (an Engine project without one): SQL `!=` would skip it.
            ->where(static function ($query): void {
                $query->whereNull('type')->orWhere('type', '!=', Application::TYPE_WORDPRESS);
            })
            ->each(function (Application $application): void {
                // Same rule as the project answer's `source` (ProjectPresenter::source()).
                if (StackDetector::context($application)['source_type'] === null) {
                    return;
                }
                if (! $this->details->hasEntry($application)) {
                    RefreshProjectSourceJob::dispatch($application->id)->onConnection('database');
                }
            });
    }
}
