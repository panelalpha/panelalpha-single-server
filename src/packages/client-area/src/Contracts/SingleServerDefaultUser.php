<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Whether the user is the single-server panel's default user (`/home`
 * `user.is_ss_default`), the only one shown the Admin Area dropdown, the
 * "Full server management" link and the Usage page's server link.
 *
 * Community's one user is the default user (the upgrade to Pro marks exactly
 * that user); always false in Multi.
 */
interface SingleServerDefaultUser
{
    public function isDefault(Authenticatable $user): bool;
}
