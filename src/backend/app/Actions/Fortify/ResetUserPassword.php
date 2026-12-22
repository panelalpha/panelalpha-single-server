<?php

namespace App\Actions\Fortify;

use App\Actions\Fortify\Concerns\RefreshesAuthenticationSessions;
use App\Http\Responses\PasswordResetRefusedResponse;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Sets a new password after a valid reset link and clears
 * `password_change_required` (as the 1.x panel did) and `password_generated`.
 * Ends the user's other sessions and API keys; the current password is refused
 * as the new one. The mailed link proves the address, so it counts as confirmed.
 *
 * The link is spent before the password is written: Laravel's broker deletes
 * the token only after this action, so parallel requests with one link would
 * all pass. Only the request that deletes the checked row may write; a refused
 * new password keeps the link.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;
    use RefreshesAuthenticationSessions;

    /**
     * @param  array{password: string, token?: mixed}  $input  the request body (Fortify passes `$request->all()`)
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->after(function (\Illuminate\Validation\Validator $validator) use ($user, $input) {
            if ($validator->errors()->has('password') || $user->password_generated || ! is_string($user->password)) {
                return;
            }
            if (Hash::check($input['password'], $user->password)) {
                $validator->errors()->add('password', UpdateUserPassword::SAME_AS_CURRENT);
            }
        })->validate();

        // Hashed before the link is spent, so a password the hasher refuses keeps the link.
        $hash = Hash::make($input['password']);

        $this->spendResetToken($user, is_string($input['token'] ?? null) ? $input['token'] : '');

        $user->forceFill([
            'password' => $hash,
            'password_change_required' => false,
            'password_generated' => false,
            'email_verified_at' => now(),
        ])->save();

        $this->refreshAuthenticationSessions($user);
        $this->revokeApiKeys($user);
    }

    /**
     * Deletes the user's reset row only if it still holds the token this
     * request presented; refuses the request when another one got there first.
     */
    private function spendResetToken(User $user, string $token): void
    {
        $name = config('auth.passwords.users.table');
        $table = DB::table(is_string($name) && $name !== '' ? $name : 'password_reset_tokens');
        $email = $user->getEmailForPasswordReset();
        $stored = $table->clone()->where('email', $email)->value('token');

        $spent = is_string($stored) && $token !== '' && Hash::check($token, $stored)
            && $table->clone()->where('email', $email)->where('token', $stored)->delete() === 1;

        if (! $spent) {
            throw ValidationException::withMessages(['email' => [PasswordResetRefusedResponse::MESSAGE]]);
        }
    }
}
