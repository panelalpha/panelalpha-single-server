<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\ExistingDnsZones;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Community's answer: no DNS servers, so no zone stands in a new domain's way.
 */
final class NoExistingDnsZones implements ExistingDnsZones
{
    public function refusal(HostingService $service, string $domain): ?string
    {
        return null;
    }
}
