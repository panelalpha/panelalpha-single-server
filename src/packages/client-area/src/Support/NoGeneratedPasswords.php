<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;

/**
 * The default: every password is the account's own. The host binds the real
 * answer (a Hub-created user has a generated password until it sets one).
 */
final class NoGeneratedPasswords implements GeneratedPasswords
{
    public function generated(Authenticatable $account): bool
    {
        return false;
    }
}
