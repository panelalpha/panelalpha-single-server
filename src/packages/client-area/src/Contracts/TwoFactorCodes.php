<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * An account's second factor, for an action that asks for it again after the
 * sign-in: whether the account has two-factor authentication on, and whether a
 * code is its authenticator's current one. The panel binds the sign-in's own
 * check (Fortify's), so a code means the same here as at the sign-in, for the
 * Client Area's users and the Admin Area's administrators alike.
 */
interface TwoFactorCodes
{
    /** Whether the account signs in with an authenticator code. */
    public function enabled(Authenticatable $account): bool;

    /** Whether `$code` is the account's current authenticator code; false without two-factor authentication. */
    public function valid(Authenticatable $account, string $code): bool;
}
