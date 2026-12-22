<?php

namespace PanelAlpha\Community\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * The first-run wizard's data step: the server name and the first user.
 */
class SetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'server_name' => ['required', 'string', 'max:255', VisibleName::strict()],
            'name' => ['nullable', 'string', 'max:255', VisibleName::strict()],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'password_confirmation' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['email.not_regex' => __('validation.email')];
    }
}
