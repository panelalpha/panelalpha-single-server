<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A reseller's branding in `/home`: the brand name and theme of the signed-in
 * reseller or a sub-user's reseller, and the user's `reseller_settings`, the
 * Client Area's gate to the Reseller Area (App.vue:106-113,
 * NavbarTopNavigation.vue:78-85). Community has no resellers.
 */
interface HomeResellerBranding
{
    /**
     * @param  array<string, mixed>  $app  the `/home` `app` block
     * @return array{app: array<string, mixed>, reseller_settings: array<string, mixed>|null}
     */
    public function forUser(Authenticatable $user, array $app): array;
}
