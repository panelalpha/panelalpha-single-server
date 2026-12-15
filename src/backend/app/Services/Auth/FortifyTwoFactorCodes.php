<?php

namespace App\Services\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PanelAlpha\ClientArea\Contracts\TwoFactorCodes;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The sign-in's own check of an authenticator code (Fortify's
 * `TwoFactorLoginRequest::hasValidCode()`), for any account that signs in
 * with Fortify's two-factor authentication: a Client Area user or an Admin
 * Area administrator. A code the provider has just accepted is not accepted
 * again within its window.
 */
final class FortifyTwoFactorCodes implements TwoFactorCodes
{
    public function __construct(private readonly TwoFactorAuthenticationProvider $provider) {}

    public function enabled(Authenticatable $account): bool
    {
        return method_exists($account, 'hasEnabledTwoFactorAuthentication') && $account->hasEnabledTwoFactorAuthentication() === true;
    }

    public function valid(Authenticatable $account, string $code): bool
    {
        if (! $account instanceof Model || ! $this->enabled($account)) {
            return false;
        }
        $secret = $account->getAttribute('two_factor_secret');
        if (! is_string($secret) || $secret === '' || $code === '') {
            return false;
        }

        try {
            $plain = Payload::string(Fortify::currentEncrypter()->decrypt($secret));
        } catch (Throwable) {
            return false;
        }

        return $plain !== '' && $this->provider->verify($plain, $code);
    }
}
