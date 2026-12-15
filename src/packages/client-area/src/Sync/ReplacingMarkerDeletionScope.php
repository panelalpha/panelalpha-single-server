<?php

namespace PanelAlpha\ClientArea\Sync;

use Illuminate\Database\Eloquent\Builder;
use PanelAlpha\ClientArea\Contracts\MirrorDeletionScope;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob;

/**
 * The `replacing_at` delete clause of the mirror.
 *
 * A row the classic-onboarding replace job is swapping is absent from the
 * Engine between its delete and create; keep it so the CA's id survives.
 * A stale marker (lost job) is ignored and the row is reconciled normally.
 */
final class ReplacingMarkerDeletionScope implements MirrorDeletionScope
{
    /**
     * @param  Builder<Application>  $query
     */
    public function apply(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->whereNull('replacing_at')
                ->orWhere('replacing_at', '<=', now()->subSeconds(ReplaceClassicOnboardingProjectJob::STALE_AFTER_SECONDS));
        });
    }
}
