<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Whether the service behind a project still takes changes (old
 * `ServiceStatusCheck`). For an inactive service every non-GET request on its
 * projects or its hosting routes answers 403, whatever the plan's
 * `remote_suspend` is; reads stay open unless it is suspended or cancelled
 * ({@see ServiceReadGate}). Cancelling the service and the onboarding domain
 * step stay open. Community has no services.
 */
interface ServiceStatusGate
{
    /** The old messages. */
    public const string SUSPENDED = 'Service suspended';

    public const string NOT_ACTIVE = 'Service not active';

    /**
     * The 403 message a change to the project is refused with, or null when
     * its service takes changes (or no service owns it).
     */
    public function projectRefusal(Application $application): ?string;

    /**
     * The 403 message a change to one of the user's services is refused with,
     * or null when it takes changes (or it is not the user's: the route
     * answers that itself).
     */
    public function serviceRefusal(Authenticatable $user, int $serviceId): ?string;
}
