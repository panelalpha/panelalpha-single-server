<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * Outcome of a login attempt (see LoginService). The controller turns the
 * status into the JSON the Client Area expects.
 */
final readonly class LoginResult
{
    public const USE_PASSWORD = 'use_password';

    public const TWO_FACTOR = 'two_factor';

    public const TWO_FACTOR_REFUSED = 'two_factor_refused';

    public const AUTHENTICATED = 'authenticated';

    public const ACCOUNT_EXISTS = 'account_exists';

    public const PASSWORD_SETUP = 'password_setup';

    public const REGISTRATION_CLOSED = 'registration_closed';

    public const NO_EMAIL = 'no_email';

    /**
     * @param  array<string, bool>  $answer  the set-password step's JSON
     */
    private function __construct(
        public string $status,
        public ?User $user = null,
        public array $answer = [],
    ) {}

    /**
     * The edition's set-password step answered instead of the password step
     * (`set_password` or `verify_email`).
     *
     * @param  array<string, bool>  $answer
     */
    public static function passwordSetup(array $answer): self
    {
        return new self(self::PASSWORD_SETUP, answer: $answer);
    }

    public static function usePassword(): self
    {
        return new self(self::USE_PASSWORD);
    }

    public static function twoFactor(): self
    {
        return new self(self::TWO_FACTOR);
    }

    /**
     * A provider login for a user with 2FA enabled: the CA cannot finish a
     * challenge after a provider login, so it is refused with a `two_factor_enabled` 422.
     */
    public static function twoFactorRefused(): self
    {
        return new self(self::TWO_FACTOR_REFUSED);
    }

    public static function authenticated(User $user): self
    {
        return new self(self::AUTHENTICATED, $user);
    }

    /**
     * The provider identity may not be linked or signed in; the social
     * controller answers the 1.x `account_already_exists` 422.
     */
    public static function accountExists(): self
    {
        return new self(self::ACCOUNT_EXISTS);
    }

    /**
     * No panel user matches and sign-up is closed; the social controller
     * answers a `registration_closed` 422.
     */
    public static function registrationClosed(): self
    {
        return new self(self::REGISTRATION_CLOSED);
    }

    /**
     * No panel user matches and the provider sent no e-mail address (or one
     * it does not confirm, for a sign-up); the social controller answers a
     * `no_email` 422.
     */
    public static function noEmail(): self
    {
        return new self(self::NO_EMAIL);
    }
}
