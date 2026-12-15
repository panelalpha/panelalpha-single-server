<?php

namespace PanelAlpha\ClientArea\Hosting;

/**
 * A panel-side probe of a user-supplied host, pinned to an address that was
 * resolved once. Injected so tests can fake it and never resolve a name or
 * open a socket. The real implementation is {@see SslProbe}.
 */
interface PinnedProbe
{
    /**
     * HTTPS GET `https://<host>/` pinned to `$address` with SNI = the host and
     * no redirect following. Returns the status code, or null when nothing answered.
     */
    public function httpsStatus(string $host, string $address): ?int;
}
