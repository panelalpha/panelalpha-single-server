<?php

namespace App\Services\Account;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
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
     * @throws ValidationException when the password does not match or the address is taken
     */
    public function updateEmail(User $user, string $email, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['Invalid Password']]);
        }

        $this->saveEmail($user, self::loginForm($email));
    }

    /**
     * The request's uniqueness rule and this save are not atomic: another
     * account can take the address in between, and the unique index refuses
     * the save. That answers as the rule does.
     *
     * @throws ValidationException
     */
    private function saveEmail(User $user, string $email): void
    {
        try {
            $user->forceFill(['email' => $email])->save();
        } catch (UniqueConstraintViolationException) {
            $user->setAttribute('email', $user->getOriginal('email'));
            throw ValidationException::withMessages(['email' => [__('validation.unique', ['attribute' => 'email'])]]);
        }
    }

    /** Login is case-insensitive, so the address is stored lower-cased. */
    private static function loginForm(string $email): string
    {
        return strtolower(trim($email));
    }
}
