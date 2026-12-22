<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\Import;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\IdnUrl;

/**
 * POST /projects/import/domain – the old `ImportDomainRequest` rules
 * for the body the CA sends (`OnboardingModalWrapper.vue:1757-1762`).
 */
final class ImportDomainRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('url')) {
            $this->merge(['url' => IdnUrl::toAscii($this->input('url'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'service_id' => ['required', 'integer'],
            // http(s) only, as the address step opens it (`WordPressUrlProbe`):
            // any other scheme would create a project for an import that
            // can never run.
            'url' => ['required', 'string', 'url:http,https'],
            'delegated_user_email' => ['nullable', 'string', 'email'],
            'user_configurable_options' => ['nullable', 'array'],
        ];
    }
}
