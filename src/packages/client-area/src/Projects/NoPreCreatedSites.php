<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;

/** No site is made ahead of time. */
final class NoPreCreatedSites implements PreCreatedSites
{
    public function isWaiting(Application $application): bool
    {
        return false;
    }

    public function offer(HostingService $service): ?Application
    {
        return null;
    }

    public function take(Authenticatable $user, HostingService $service, array $params): ?Application
    {
        return null;
    }
}
