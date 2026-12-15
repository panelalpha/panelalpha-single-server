<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\ServiceReadGate;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community has no services to suspend: every read goes on.
 */
final class NoServiceReadGate implements ServiceReadGate
{
    public function projectReadRefusal(Application $application): ?string
    {
        return null;
    }
}
