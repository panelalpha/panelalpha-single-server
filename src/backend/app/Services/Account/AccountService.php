<?php

namespace App\Services\Account;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * My-account profile rules. The controller validates the
 * request; the rules that need the current user (password confirmation before
 * an e-mail change, which fields are writable) live here.
 */
final class AccountService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $user, array $attributes): void
    {
        $user->fill($attributes);

        // `name` is the stored full name the screens show: first and last name,
        // else the company (as 1.x derived it), else the e-mail's local part
        // (as CreateUser sets it).
        if ($user->isDirty(['first_name', 'last_name', 'company_name'])) {
            $full = trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
            $derived = $full !== '' ? $full : trim((string) $user->company_name);
            if ($derived === '') {
                $local = strstr((string) $user->email, '@', true);
                $derived = $local === false || $local === '' ? (string) $user->email : $local;
            }
            $user->name = $derived;
        }

        $user->save();
    }

    /**
     * Change the e-mail after confirming the current password.
     *
     * @throws ValidationException when the password does not match
     */
    public function updateEmail(User $user, string $email, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['Invalid Password']]);
        }

        // Login is case-insensitive, so store the address lower-cased.
        $user->forceFill(['email' => strtolower(trim($email))])->save();
    }
}
