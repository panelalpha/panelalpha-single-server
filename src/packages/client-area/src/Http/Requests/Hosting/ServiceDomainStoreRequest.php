<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * POST /services/{id}/domains – the onboarding domain step, including the files-source body.
 *
 * The domain is lower-cased on input: the Engine stores it lower-case, so a
 * mixed-case one would be echoed in this answer and the install's `url` and
 * then read back lower-case a moment later.
 *
 * No domain (none sent, or null) lets the step pick one; a domain of only
 * spaces is a name like any other and invalid. The global middleware trims
 * it to null, so it is read from the body as sent.
 */
final class ServiceDomainStoreRequest extends FormRequest
{
    private bool $blankDomain = false;

    protected function prepareForValidation(): void
    {
        $sent = $this->sentDomain();
        $this->blankDomain = is_string($sent) && trim($sent) === '';

        $domain = $this->input('domain');
        if (is_string($domain)) {
            $this->merge(['domain' => Str::lower($domain)]);
        }
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->blankDomain) {
                    $validator->errors()->add('domain', 'Invalid domain name.');
                }
            },
        ];
    }

    /**
     * The `domain` of the body before the global TrimStrings and
     * ConvertEmptyStringsToNull middleware rewrote it.
     */
    private function sentDomain(): mixed
    {
        if (! $this->isJson()) {
            return $this->input('domain');
        }
        $body = json_decode($this->getContent(), true);

        return is_array($body) ? ($body['domain'] ?? null) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'domain' => ['sometimes', 'nullable', 'string', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'username' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Only the two sources the step knows: any other value would fall
            // through to the plain domain step and create an empty project.
            'source_type' => ['sometimes', 'nullable', 'string', 'in:git,files'],
            'repo_url' => ['sometimes', 'nullable', 'string'],
            'token' => ['sometimes', 'nullable', 'string'],
            'branch' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
