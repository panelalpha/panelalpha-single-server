<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * A panel user's e-mail address as the forms take it: login compares it
 * lower-cased and trimmed (`LoginService`), so the password reset finds the
 * account the same way. The reset broker looks the address up as stored, and
 * SQLite compares `email` case-sensitively.
 */
final class AccountEmail
{
    /**
     * The address the matching account stores, else the input lower-cased and
     * trimmed; a value that is not a string is left for the validation to refuse.
     */
    public static function stored(mixed $email): mixed
    {
        if (! is_string($email)) {
            return $email;
        }
        $normal = mb_strtolower(trim($email));
        $stored = self::matching($email)->value('email');

        return is_string($stored) ? $stored : $normal;
    }

    /**
     * The users with this address in any case. SQLite's `LOWER()` folds ASCII
     * only (`Ü` stays `Ü`): addresses are stored `mb_strtolower()`ed and the
     * input is compared that way; its ASCII-only fold still finds a row stored
     * before with an upper-case letter beyond ASCII.
     *
     * @return Builder<User>
     */
    public static function matching(string $email): Builder
    {
        $email = trim($email);

        return User::query()->where(static function (Builder $query) use ($email): void {
            $query->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])
                ->orWhereRaw('LOWER(email) = ?', [strtolower($email)]);
        });
    }
}
