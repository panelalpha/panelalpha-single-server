<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * A reseller's brand by the host the Client Area is opened on (old
 * `AuthController::getResellerOfCurrentBrand()`), shown to guests too. The
 * signed-in user's own reseller brand ({@see HomeResellerBranding}) wins.
 */
interface HostResellerBranding
{
    /**
     * @param  array<string, mixed>  $app  the `/home` `app` block
     * @return array<string, mixed> the block with the brand of the reseller whose domain `$host` is
     */
    public function forHost(string $host, array $app): array;
}
