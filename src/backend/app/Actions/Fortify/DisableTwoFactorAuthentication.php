<?php

namespace App\Actions\Fortify;

use App\Actions\Fortify\Concerns\RefreshesAuthenticationSessions;
use App\Models\User;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;

/**
 * Fortify's 2FA switch-off, which also ends the user's other sessions and
 * rotates the remember token, as confirming 2FA and a password change do: a
 * device that should no longer pass the challenge must sign in again. With
 * 2FA already off nothing changes, so the other devices stay signed in.
 */
final class DisableTwoFactorAuthentication extends FortifyDisableTwoFactorAuthentication
{
    use RefreshesAuthenticationSessions;

    /**
     * @param  mixed  $user
     */
    public function __invoke($user)
    {
        $hadTwoFactor = self::hasTwoFactor($user);

        parent::__invoke($user);

        if ($hadTwoFactor) {
            $this->refreshAuthenticationSessions($user);
        }
    }

    /** The same fields Fortify's switch-off clears. */
    private static function hasTwoFactor(mixed $user): bool
    {
        return $user instanceof User
            && ($user->two_factor_secret !== null
                || $user->two_factor_recovery_codes !== null
                || $user->two_factor_confirmed_at !== null);
    }
}
