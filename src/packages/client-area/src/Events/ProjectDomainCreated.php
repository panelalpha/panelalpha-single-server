<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A project domain was created on the Engine (the CA's
 * `ServerAccountService::createDomain()` or the admin
 * `ServiceDomainController::store()`), or a project was created with its
 * main domain (type {@see self::MAIN}, dispatched by the paid edition's
 * `ApplicationProvisioner` for every new project). Dispatched after the
 * Engine call; the paid edition listens to create the domain's DNS zone and
 * e-mail domain.
 */
final class ProjectDomainCreated
{
    use Dispatchable;

    /** The type of a project's main domain, the one the project was created with. */
    public const string MAIN = 'main';

    /**
     * @param  bool  $orderSsl  false when the client added it without ordering a certificate
     */
    public function __construct(
        public readonly Application $application,
        public readonly string $domain,
        public readonly string $type,
        public readonly bool $orderSsl = true,
    ) {}
}
