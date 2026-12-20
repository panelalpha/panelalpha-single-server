<?php

namespace App\Http\Requests\Account;

use App\Support\DeviceDetection;
use App\Support\PanelLanguageList;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;

/**
 * PUT /api/user/edit – the 1.x profile rules: both names at most 255 characters
 * and optional, `language` an available language, `new_device_detection` one of
 * the signal sets.
 *
 * Not stricter than the 1.x endpoint: a name the wizard or an import wrote must
 * still save, or the user could not change anything else in the profile.
 */
final class ProfileUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['nullable', 'string', 'max:255', $this->showable()],
            'last_name' => ['nullable', 'string', 'max:255', $this->showable()],
            'company_name' => ['nullable', 'string', 'max:255', $this->showable()],
            'language' => ['nullable', 'string', Rule::in(PanelLanguageList::all())],
            'new_device_detection' => ['nullable', 'string', Rule::in(DeviceDetection::SIGNALS)],
            'email' => ['sometimes', 'required', $this->unchangedEmail()],
        ];
    }

    /**
     * The address changes only through `PUT /api/user/edit/email`, with the
     * password; the current address sent back unchanged passes. A blank one
     * is refused by `required`: the column takes no NULL.
     */
    private function unchangedEmail(): Closure
    {
        $current = $this->user()?->getAttribute('email');

        return function (string $attribute, mixed $value, Closure $fail) use ($current): void {
            if ($value !== $current) {
                $fail('The email address is changed with Change Email Address (PUT /api/user/edit/email), not with the profile.');
            }
        };
    }

    /**
     * A name with a NUL byte or text-direction characters shows blank or
     * reversed wherever the panel prints it. A stored name sent back
     * unchanged still passes, so the rest of the profile can be saved.
     */
    private function showable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || $value === $this->user()?->getAttribute($attribute)) {
                return;
            }
            if (preg_match(UserApiTokenStoreRequest::UNSHOWABLE, $value) === 1) {
                $fail('The '.str_replace('_', ' ', $attribute).' cannot contain control or text-direction characters.');
            }
        };
    }
}
