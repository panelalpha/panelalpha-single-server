<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /projects/{application}/site-protection/password – the site password
 * (spaces count: `password` is never trimmed) and an optional username,
 * which Basic auth cannot carry with a colon.
 */
final class SitePasswordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:64', 'regex:/^[^:\x00-\x1F\x7F]+$/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.regex' => 'The username cannot contain a colon or control characters.',
        ];
    }
}
