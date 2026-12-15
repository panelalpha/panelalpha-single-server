<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The IPv4 addresses of the server the projects run on, shown when a project's
 * own list (`config.ip_addresses.ipv4`) is empty so the DNS instructions still
 * have an A record. Read from cached Engine system info, never the Engine.
 * Only the Community host binds it; otherwise the list is empty.
 */
interface ServerIpv4Addresses
{
    /**
     * @return list<string>
     */
    public function addresses(): array;
}
