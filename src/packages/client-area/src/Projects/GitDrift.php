<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Git page's drift banner: a connected checkout with local changes, which
 * block a pull and a branch change until they are pushed or discarded. The
 * Engine's status says only that the tree is dirty, not which files changed,
 * so an ignored banner comes back once the checkout has been seen clean and
 * gets dirty again (the old panel compared the changed files instead).
 */
final class GitDrift
{
    public function ignore(Application $application): void
    {
        $application->forceFill(['git_drift_ignored_at' => now()])->save();
    }

    /**
     * @param  array<string, mixed>  $status  Engine git/status `data`
     */
    public function forgetIgnoreOnceClean(Application $application, array $status): void
    {
        if ($application->git_drift_ignored_at === null || ! self::isClean($status)) {
            return;
        }

        $application->forceFill(['git_drift_ignored_at' => null])->save();
    }

    public static function isIgnored(Application $application): bool
    {
        return $application->git_drift_ignored_at !== null;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private static function isClean(array $status): bool
    {
        return Payload::bool($status['repository_exists'] ?? null) === true
            && Payload::bool($status['dirty'] ?? null) === false;
    }
}
