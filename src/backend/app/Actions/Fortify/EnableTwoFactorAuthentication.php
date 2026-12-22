<?php

namespace App\Actions\Fortify;

use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;

/**
 * Fortify's 2FA enable, where `force` replaces only a secret that is not
 * confirmed yet. On a confirmed 2FA it would swap the secret and every
 * recovery code with no new confirmation, so a repeated call locks the user out.
 */
final class EnableTwoFactorAuthentication extends FortifyEnableTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  bool  $force
     * @return void
     */
    public function __invoke($user, $force = false)
    {
        $confirmed = $user instanceof Model && $user->getAttribute('two_factor_confirmed_at') !== null;

        parent::__invoke($user, $force === true && ! $confirmed);
    }
}
