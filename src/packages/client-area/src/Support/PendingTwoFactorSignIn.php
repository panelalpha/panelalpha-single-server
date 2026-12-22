<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;

/**
 * A sign-in whose password was right and that waits for the two-factor code.
 * It lives in the session under the keys Fortify's challenge reads, and no
 * session row names its account, so ending the account's sessions cannot reach
 * it. The stamp does: whatever changes the password or replaces the
 * remember-me token (a password change or reset, an archive, a disabled admin)
 * ends the pending sign-in too.
 */
final class PendingTwoFactorSignIn
{
    private const string STAMP = 'login.stamp';

    public static function start(Session $session, Authenticatable $account, bool $remember): void
    {
        $session->put('login.id', $account->getAuthIdentifier());
        $session->put('login.remember', $remember);
        $session->put(self::STAMP, self::stamp($account));
    }

    public static function isCurrent(Session $session, Authenticatable $account): bool
    {
        return hash_equals(self::stamp($account), Payload::string($session->get(self::STAMP)));
    }

    public static function forget(Session $session): void
    {
        $session->forget(['login.id', 'login.remember', self::STAMP]);
    }

    private static function stamp(Authenticatable $account): string
    {
        return hash('sha256', Payload::string($account->getAuthPassword()).'|'.Payload::string($account->getRememberToken()));
    }
}
