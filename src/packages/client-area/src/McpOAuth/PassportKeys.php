<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Passport;
use phpseclib4\Crypt\RSA;
use RuntimeException;

/**
 * Passport's signing keys, made the first time an OAuth server is built, the
 * way Passport's own `passport:keys` makes them (phpseclib, 4096 bits, the
 * private key 0600). The command itself is registered only in the console, and
 * the first build is a web request. They live in the storage directory, which is
 * the persistent `/app/data` volume, so a redeploy keeps every connected MCP
 * client signed in. `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` win when set.
 */
final class PassportKeys
{
    public static function ensure(): void
    {
        if (config('passport.private_key') !== null && config('passport.public_key') !== null) {
            return;
        }

        $private = Passport::keyPath('oauth-private.key');
        $public = Passport::keyPath('oauth-public.key');
        if (is_file($private) && is_file($public)) {
            return;
        }

        // Two first requests at once must not write two different pairs.
        $lock = fopen(Passport::keyPath('oauth-keys.lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the Passport key directory.');
        }

        try {
            if (! is_file($private) || ! is_file($public)) {
                $key = RSA::createKey(4096);
                file_put_contents($public, (string) $key->getPublicKey());
                file_put_contents($private, (string) $key);
                chmod($public, 0660);
                chmod($private, 0600);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
