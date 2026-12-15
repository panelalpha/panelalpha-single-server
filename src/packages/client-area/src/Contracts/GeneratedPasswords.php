<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Whether the panel made the account's password itself, so the user never saw
 * it (Hub-created user, sign-up without a password). The env file gate then
 * does not ask for it while two-factor authentication is off.
 */
interface GeneratedPasswords
{
    public function generated(Authenticatable $account): bool;
}
