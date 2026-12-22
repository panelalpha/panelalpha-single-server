<?php

namespace PanelAlpha\ClientArea\Listeners;

use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;

/**
 * A domain that was added, removed or renamed has other certificates on the
 * Engine at once (a removed domain's custom certificate is deleted with it),
 * so the panel's short-lived ssl-check of its names is dropped.
 */
final class ForgetSslCheckOnDomainChange
{
    public function __construct(private readonly SslCertificateService $ssl) {}

    public function handle(ProjectDomainCreated|ProjectDomainDeleted|ProjectDomainChanged $event): void
    {
        $names = $event instanceof ProjectDomainChanged
            ? [(string) $event->oldDomain, $event->newDomain]
            : [$event->domain];

        foreach ($names as $name) {
            if ($name !== '') {
                $this->ssl->forgetSslCheck($event->application, $name);
            }
        }
    }
}
