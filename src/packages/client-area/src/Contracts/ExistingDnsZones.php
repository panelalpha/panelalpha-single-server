<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Whether a new domain's DNS zone already exists on the service's DNS server
 * without being the service's. Such a zone (maybe another customer's) is not
 * taken over and would keep answering with records the client cannot see, so
 * the domain is refused before the Engine adds it and the admin decides. A
 * domain whose e-mail domain another service still has is refused the same way.
 */
interface ExistingDnsZones
{
    /**
     * The refusal shown on the domain field, or null when the domain may be added.
     */
    public function refusal(HostingService $service, string $domain): ?string;
}
