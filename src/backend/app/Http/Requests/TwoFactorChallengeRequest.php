<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's sign-in code check, for the Client Area and the Admin Area alike
 * (bound in place of {@see TwoFactorLoginRequest}).
 *
 * The two-factor secret is sealed with the application key. When that key
 * changed, the challenge answers a 422 `two_factor_secret_unreadable` naming the
 * way back in (2FA turned off by the server command or by an administrator).
 */
final class TwoFactorChallengeRequest extends TwoFactorLoginRequest
{
    public const string UNREADABLE = 'two_factor_secret_unreadable';

    public const string ADMIN_MESSAGE = 'Your two-factor secret cannot be read: the panel\'s application key changed since it was set. On the panel\'s server, turn two-factor authentication off for your account with `php artisan admin:disable-two-factor-authentication <your e-mail>`, sign in and set it up again.';

    public const string USER_MESSAGE = 'Your two-factor secret cannot be read: the panel\'s application key changed since it was set. Ask your provider to turn two-factor authentication off for your account (on a panel you run yourself: `php artisan users:update <your e-mail> --disable-two-factor` on its server), then sign in and set it up again.';

    public function hasValidCode()
    {
        try {
            return parent::hasValidCode();
        } catch (DecryptException) {
            throw $this->unreadable('code');
        }
    }

    public function validRecoveryCode()
    {
        try {
            return parent::validRecoveryCode();
        } catch (DecryptException) {
            throw $this->unreadable('recovery_code');
        }
    }

    private function unreadable(string $field): HttpResponseException
    {
        $message = $this->routeIs('admin.*') ? self::ADMIN_MESSAGE : self::USER_MESSAGE;

        return new HttpResponseException(new JsonResponse(['message' => $message, 'code' => self::UNREADABLE, 'errors' => [$field => [$message]]], 422));
    }
}
