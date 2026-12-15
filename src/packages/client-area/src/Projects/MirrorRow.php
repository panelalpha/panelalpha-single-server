<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Events\ProjectsUnmirrored;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The panel's row of a project on an Engine.
 */
final class MirrorRow
{
    /**
     * Delete the row of a project the Engine no longer has (or is about to
     * lose). The row also leaves its owners' Connect AI scopes, as a row a
     * sync drops does.
     */
    public static function forget(Application $application): void
    {
        $engineId = $application->engine_id;
        $application->delete();

        ProjectsUnmirrored::dispatch($engineId);
    }
}
