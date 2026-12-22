<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PanelAlpha\ClientArea\Support\EmailSpellings;

/**
 * A panel user's e-mail address as the forms take it: login compares it
 * lower-cased and trimmed (`LoginService`), so the password reset finds the
 * account the same way. The reset broker looks the address up as stored, and
 * SQLite compares `email` case-sensitively.
 */
final class AccountEmail
{
    /**
     * The address the matching account stores, else the input as the panel would
     * store it; a value that is not a string is left for the validation to refuse.
     */
    public static function stored(mixed $email): mixed
    {
        if (! is_string($email)) {
            return $email;
        }

        return self::account($email)->email ?? EmailSpellings::stored($email);
    }

    /**
     * The account that signs in with this address, in any case and Unicode
     * spelling. An archived account has none: its renamed address is no login.
     */
    public static function account(string $email): ?User
    {
        return User::query()
            ->whereIn(DB::raw('LOWER(email)'), EmailSpellings::lowered($email))
            ->orderBy('id')
            ->get()
            ->first(static fn (User $user): bool => ! $user->isArchived());
    }
}
