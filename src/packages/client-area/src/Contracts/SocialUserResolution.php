<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The answer of {@see SocialUserResolver::find()}: the user to sign in, or the
 * reason there is none.
 */
final readonly class SocialUserResolution
{
    /** The identity belongs to `$user`. */
    public const string FOUND = 'found';

    /** No user matches and a new one may be created. */
    public const string REGISTER = 'register';

    /** A user with this e-mail exists but the identity may not be linked to it. */
    public const string ACCOUNT_EXISTS = 'account_exists';

    /** No user matches and sign-up is closed. */
    public const string REGISTRATION_CLOSED = 'registration_closed';

    /** No user matches and the provider sent no e-mail address, or one it does not confirm. */
    public const string NO_EMAIL = 'no_email';

    private function __construct(
        public string $status,
        public ?PanelUser $user = null,
    ) {}

    public static function found(PanelUser $user): self
    {
        return new self(self::FOUND, $user);
    }

    public static function register(): self
    {
        return new self(self::REGISTER);
    }

    public static function accountExists(): self
    {
        return new self(self::ACCOUNT_EXISTS);
    }

    public static function registrationClosed(): self
    {
        return new self(self::REGISTRATION_CLOSED);
    }

    public static function noEmail(): self
    {
        return new self(self::NO_EMAIL);
    }
}
