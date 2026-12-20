<?php

namespace App\Actions\Fortify;

use App\Actions\Fortify\Concerns\RefreshesAuthenticationSessions;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;

/**
 * Fortify's 2FA switch-off, which also ends the user's other sessions and
 * rotates the remember token, as confirming 2FA and a password change do: a
 * device that should no longer pass the challenge must sign in again.
 */
final class DisableTwoFactorAuthentication extends FortifyDisableTwoFactorAuthentication
{
    use RefreshesAuthenticationSessions;

    /**
     * @param  mixed  $user
     */
    public function __invoke($user)
    {
        parent::__invoke($user);

        $this->refreshAuthenticationSessions($user);
    }
}
