<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Support\RedirectUrl;

/**
 * PUT /server-accounts/{id}/domains/{domain} – the old ServerAccount\
 * DomainUpdateRequest, aligned with the Engine's DomainUpdateRequest.
 */
final class DomainUpdateRequest extends FormRequest
{
    private const array SWITCHES = ['redirect_enabled', 'force_https_redirect'];

    /**
     * The validated fields, the switches as booleans: the `boolean` rule takes
     * `"1"` and `"0"`, and the Engine reads a switch with `=== true`.
     *
     * @return array<string, mixed>
     */
    public function params(): array
    {
        $params = $this->validated();
        foreach (array_intersect(self::SWITCHES, array_keys($params)) as $switch) {
            $params[$switch] = $this->boolean($switch);
        }

        return $params;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('redirect_url')) {
            $this->merge(['redirect_url' => RedirectUrl::normalize($this->input('redirect_url'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_root' => [
                'sometimes',
                'string',
                'max:4096',
                'regex:/^\/(?:[A-Za-z0-9._~@+,=-]+\/?)*$/D',
                'not_regex:/(?:^|\/)\.\.(?:\/|$)/',
            ],
            'redirect_enabled' => ['sometimes', 'boolean'],
            'redirect_url' => [
                Rule::requiredIf(fn (): bool => $this->boolean('redirect_enabled')),
                'nullable',
                // Before `url`, so its message is the first: only an http(s)
                // target is one a visitor's browser follows.
                'regex:/^https?:\/\//i',
                'url',
                'max:2048',
                'not_regex:/[\s"\'\\\\$;{}`]/',
            ],
            'force_https_redirect' => ['sometimes', 'boolean'],
            // `list`: an object's values would replace the alias list and drop `www.`. The Engine
            // reads null as an empty list, so it would remove every alias: only `[]` does.
            'aliases' => ['sometimes', 'array', 'list'],
            'aliases.*' => ['nullable', 'string', 'distinct:ignore_case'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'redirect_url.required' => 'Enter the URL to redirect the domain to.',
            'redirect_url.regex' => 'The redirect url must be an http or https URL.',
        ];
    }
}
