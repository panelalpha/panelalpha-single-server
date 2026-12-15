<?php

namespace App\Actions\Fortify;

use App\Actions\Fortify\Concerns\RefreshesAuthenticationSessions;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Fortify's 2FA confirmation with the same wrong-code message as every other
 * 2FA screen ({@see \App\Http\Responses\TwoFactorCodeRefusedResponse}).
 * Confirming ends the user's other sessions and rotates the remember token.
 */
final class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    use RefreshesAuthenticationSessions;

    public const MESSAGE = 'The entered code is invalid.';

    /**
     * @param  mixed  $user
     * @param  string  $code
     *
     * @throws ValidationException
     */
    public function __invoke($user, $code)
    {
        // Fortify hashes the code, which an array or object would turn into a 500.
        if (is_array($code) || is_object($code)) {
            throw ValidationException::withMessages([
                'code' => [__('validation.string', ['attribute' => 'code'])],
            ])->errorBag('confirmTwoFactorAuthentication');
        }

        try {
            parent::__invoke($user, $code);
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                'code' => [self::MESSAGE],
            ])->errorBag('confirmTwoFactorAuthentication');
        }

        // Sessions and remember-me cookies that never passed the challenge
        // end, as after a password change; this device's session is regenerated.
        $this->refreshAuthenticationSessions($user);
    }
}
