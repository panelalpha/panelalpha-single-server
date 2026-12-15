<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob;

/**
 * The classic-onboarding state of a mirror row, read from the
 * `onboarding_at` / `replacing_at` columns. The Engine attaches a git source
 * to a container project only, so the panel replaces the classic project the
 * CA's plain domain step creates.
 */
final class ClassicOnboardingState
{
    /**
     * Whether the classic-onboarding git replacement is still swapping this
     * row's Engine project. A marker older than the job's wall-clock cap plus
     * its maximum backoff is stale (the job was lost). Mirrors
     * {@see \PanelAlpha\ClientArea\Sync\ReplacingMarkerDeletionScope}.
     */
    public static function isReplacing(Application $application): bool
    {
        return $application->replacing_at !== null
            && $application->replacing_at->gt(now()->subSeconds(ReplaceClassicOnboardingProjectJob::STALE_AFTER_SECONDS));
    }

    /**
     * Whether this is still the **untouched** project the plain domain step
     * created (`onboarding_at` set, the files marker never set). Only such a
     * project may be replaced by the git-onboarding job, which clears
     * `onboarding_at` when its create lands.
     */
    public static function isUntouchedOnboardingProject(Application $application): bool
    {
        return $application->onboarding_at !== null
            && $application->onboarding_files_at === null;
    }
}
