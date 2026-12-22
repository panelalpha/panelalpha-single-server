<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\Import;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\IdnUrl;

/**
 * GET /projects/import/test-wordpress-url – the old `testWordpressUrl` rules
 * for the query the CA builds (`OnboardingImportUrlModal.vue:232-237`), plus
 * the service the site is imported into.
 */
final class ImportTestUrlRequest extends FormRequest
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
            'url' => ['required', 'url'],
            'ip_address' => ['nullable', 'ip'],
            'service_id' => ['nullable', 'integer'],
        ];
    }
}
