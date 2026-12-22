<?php

namespace App\Http\Requests\Account;

use App\Support\DeviceDetection;
use App\Support\PanelLanguageList;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\VisibleName;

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
            'first_name' => ['nullable', 'string', 'max:255', $this->visible('first_name')],
            'last_name' => ['nullable', 'string', 'max:255', $this->visible('last_name')],
            'company_name' => ['nullable', 'string', 'max:255', $this->visible('company_name')],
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
     * A stored name sent back unchanged still passes, so the rest of the
     * profile can be saved.
     */
    private function visible(string $field): VisibleName
    {
        return VisibleName::strict(Payload::nullableString($this->user()?->getAttribute($field)));
    }
}
