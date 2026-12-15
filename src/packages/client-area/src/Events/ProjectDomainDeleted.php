<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A project domain was deleted on the Engine (the CA's
 * `ServerAccountService::deleteDomain()` or the admin
 * `ServiceDomainController::destroy()`), or a project went with its main
 * domain (`ProjectService::delete()`, type {@see ProjectDomainCreated::MAIN}).
 * Dispatched after the Engine call; the paid edition listens to remove the
 * domain's DNS zone and e-mail domain.
 */
final class ProjectDomainDeleted
{
    use Dispatchable;

    public function __construct(
        public readonly Application $application,
        public readonly string $domain,
        public readonly string $type,
    ) {}
}
