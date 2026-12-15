<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A user deleted one of their projects in the Client Area, so the paid Admin
 * Area can notify the admins (the Client Area must not know it).
 * {@see \PanelAlpha\ClientArea\Projects\ProjectService::announceUserDelete()}
 * dispatches it once the Engine and the mirror are clean.
 */
final class ProjectDeletedByUser
{
    use Dispatchable;

    public function __construct(public readonly Application $application) {}
}
