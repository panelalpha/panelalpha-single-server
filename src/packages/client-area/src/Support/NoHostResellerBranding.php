<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\HostResellerBranding;

/**
 * Community's answer: no resellers, so no host carries a reseller's brand.
 */
final class NoHostResellerBranding implements HostResellerBranding
{
    public function forHost(string $host, array $app): array
    {
        return $app;
    }
}
