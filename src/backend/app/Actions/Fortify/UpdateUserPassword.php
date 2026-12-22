<?php

namespace App\Actions\Fortify;

use App\Actions\Fortify\Concerns\RefreshesAuthenticationSessions;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

/**
 * Changes the authenticated user's password; the current-password error goes on
 * `current_password`, and a password generated at setup skips that check. The
 * same password is refused (it would only end the other sessions).
 *
 * The new password is written only over the one the request checked, so a
 * concurrent change validated against the same old password is refused.
 *
 * A change the administrator required is a reset, so it revokes the user's API
 * keys too; a routine change keeps them, as the user's integrations use them.
 */
class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;
    use RefreshesAuthenticationSessions;

    public const string SAME_AS_CURRENT = 'The new password must be different from your current password.';

    public const string CHANGED_MEANWHILE = 'Your password was changed by another request. Reload the page and try again.';

    /**
     * @param  array{current_password?: string, password: string}  $input
     */
    public function update(User $user, array $input): void
    {
        $rules = ['password' => $this->passwordRules()];
        if (! $user->password_generated) {
            $rules['current_password'] = ['required', 'string'];
        }

        Validator::make($input, $rules)->after(function (\Illuminate\Validation\Validator $validator) use ($user, $input) {
            if ($user->password_generated) {
                return;
            }
            // The after hook runs even when the `string` rule failed; Hash::check() needs a string.
            if (! is_string($input['current_password'] ?? null) || ! Hash::check($input['current_password'], $user->password)) {
                $validator->errors()->add('current_password', 'The provided password does not match your current password.');

                return;
            }
            // Checked only after the current password matched, so the answer
            // cannot be used to guess the password.
            if (is_string($input['password'] ?? null) && Hash::check($input['password'], $user->password)) {
                $validator->errors()->add('password', self::SAME_AS_CURRENT);
            }
        })->validate();

        $required = (bool) $user->password_change_required;
        $hash = Hash::make($input['password']);
        $query = User::query()->whereKey($user->getKey());
        $checked = $user->getRawOriginal('password');
        if (is_string($checked)) {
            $query->where('password', $checked);
        } else {
            $query->whereNull('password');
        }
        $changed = $query->update([
            'password' => $hash,
            'password_change_required' => false,
            'password_generated' => false,
        ]);
        if ($changed !== 1) {
            throw ValidationException::withMessages([
                $user->password_generated ? 'password' : 'current_password' => [self::CHANGED_MEANWHILE],
            ]);
        }

        $user->forceFill([
            'password' => $hash,
            'password_change_required' => false,
            'password_generated' => false,
        ]);
        self::announceQueryUpdate($user);

        $this->refreshAuthenticationSessions($user);
        if ($required) {
            $this->revokeApiKeys($user);
        }
    }

    /**
     * A query update raises no model event, and what a new password ends (reset
     * links, sign-in links) listens for one.
     */
    private static function announceQueryUpdate(User $user): void
    {
        $user->syncChanges();
        $user->syncOriginalAttributes(['password', 'password_change_required', 'password_generated']);
        User::getEventDispatcher()?->dispatch('eloquent.updated: '.User::class, $user);
    }
}
