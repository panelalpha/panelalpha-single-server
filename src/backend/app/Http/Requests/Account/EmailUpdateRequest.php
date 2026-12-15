<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT /api/user/edit/email – the 1.x rules, plus a case-insensitive uniqueness
 * check because login is case-insensitive.
 */
final class EmailUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();
        $currentKey = $user?->getKey();

        return [
            'password' => ['required', 'string'],
            'email' => [
                'required',
                'string',
                // `filter` (FILTER_VALIDATE_EMAIL) takes ASCII only: a non-ASCII
                // look-alike of a stored address would pass the ASCII-folding
                // duplicate check. An IDN domain goes in as punycode.
                'email:rfc,filter',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) use ($currentKey): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = User::query()
                        ->whereRaw('LOWER(email) = ?', [strtolower($value)])
                        ->when($currentKey !== null, fn ($query) => $query->whereKeyNot($currentKey))
                        ->exists();

                    if ($exists) {
                        $fail('The email has already been taken.');
                    }
                },
                Rule::unique('users', 'email')->ignore($currentKey), // exact duplicate, cheap index hit
            ],
        ];
    }
}
