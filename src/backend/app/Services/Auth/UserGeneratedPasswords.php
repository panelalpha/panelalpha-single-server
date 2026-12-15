<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;

/**
 * A user made with a generated password (`CreateUser::createWithGeneratedPassword()`)
 * keeps `users.password_generated` until it sets a password of its own.
 */
final class UserGeneratedPasswords implements GeneratedPasswords
{
    public function generated(Authenticatable $account): bool
    {
        return $account instanceof User && $account->password_generated === true;
    }
}
