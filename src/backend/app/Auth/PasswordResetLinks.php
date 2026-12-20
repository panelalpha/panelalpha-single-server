<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Spends a user's reset links when the address or the password they were sent
 * for changes, or the account is deleted. A link is stored by address only, so
 * it would otherwise reset whichever account holds that address next.
 */
final class PasswordResetLinks
{
    public function updated(User $user): void
    {
        if ($user->wasChanged(['email', 'password'])) {
            self::forget([Payload::string($user->getOriginal('email')), $user->getEmailForPasswordReset()]);
        }
    }

    public function deleted(User $user): void
    {
        self::forget([$user->getEmailForPasswordReset()]);
    }

    /**
     * @param  list<string>  $emails
     */
    private static function forget(array $emails): void
    {
        $name = config('auth.passwords.users.table');
        DB::table(is_string($name) && $name !== '' ? $name : 'password_reset_tokens')
            ->whereIn(DB::raw('LOWER(email)'), array_map(strtolower(...), $emails))
            ->delete();
    }
}
