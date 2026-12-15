<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community has no services to suspend: every change goes on.
 */
final class NoServiceStatusGate implements ServiceStatusGate
{
    public function projectRefusal(Application $application): ?string
    {
        return null;
    }

    public function serviceRefusal(Authenticatable $user, int $serviceId): ?string
    {
        return null;
    }
}
