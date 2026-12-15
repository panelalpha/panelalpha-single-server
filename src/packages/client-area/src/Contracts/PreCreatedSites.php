<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Sites made ahead of time for clients who have not signed up yet (old
 * pre-created trial accounts): a trial service's first site is one of them
 * instead of a new install.
 */
interface PreCreatedSites
{
    /**
     * Whether the project still waits for its client, so nobody is told
     * about it.
     */
    public function isWaiting(Application $application): bool;

    /**
     * The ready site the service's first install would get, if any (old
     * `Service::findPreCreatedInstance()`).
     */
    public function offer(HostingService $service): ?Application;

    /**
     * Hand a ready site over to the service (old
     * `Service::assignPreCreatedInstance()`); null when the service gets none
     * and the install goes on as usual.
     *
     * @param  array<string, mixed>  $params  the validated install form
     *
     * @throws ValidationException another install of the service is running
     */
    public function take(Authenticatable $user, HostingService $service, array $params): ?Application;
}
