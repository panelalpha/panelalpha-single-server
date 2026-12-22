<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * POST /services/{id}/domains – the onboarding domain step, including the files-source body.
 *
 * The domain is lower-cased on input: the Engine stores it lower-case, so a
 * mixed-case one would be echoed in this answer and the install's `url` and
 * then read back lower-case a moment later.
 *
 * No domain (none sent, or null) lets the step pick one; a domain of only
 * spaces is a name like any other and invalid. The global middleware trims
 * it to null, so it is read from the body as sent. The files source without a
 * domain names the project after `name`, so a name of only spaces is refused too.
 *
 * `install_type` and `instance_template_id` are the ones the WordPress install
 * after this step will send: with them a template that cannot be installed on
 * the service's server is refused before the project is made.
 */
final class ServiceDomainStoreRequest extends FormRequest
{
    private bool $blankDomain = false;

    private bool $blankFilesName = false;

    protected function prepareForValidation(): void
    {
        $this->blankDomain = $this->sentBlank('domain');
        $this->blankFilesName = $this->input('source_type') === 'files'
            && ! is_string($this->sent('domain'))
            && $this->sentBlank('name');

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
                if ($this->blankFilesName) {
                    $validator->errors()->add('name', 'The name field is required.');
                }
            },
        ];
    }

    private function sentBlank(string $field): bool
    {
        $sent = $this->sent($field);

        return is_string($sent) && trim($sent) === '';
    }

    /**
     * A field of the body before the global TrimStrings and
     * ConvertEmptyStringsToNull middleware rewrote it.
     */
    private function sent(string $field): mixed
    {
        if (! $this->isJson()) {
            return $this->input($field);
        }
        $body = json_decode($this->getContent(), true);

        return is_array($body) ? ($body[$field] ?? null) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'domain' => ['sometimes', 'nullable', 'string', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255', new VisibleName],
            'username' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Only the two sources the step knows: any other value would fall
            // through to the plain domain step and create an empty project.
            'source_type' => ['sometimes', 'nullable', 'string', 'in:git,files'],
            'install_type' => ['sometimes', 'nullable', 'string', 'in:clean,template,clone'],
            'instance_template_id' => ['sometimes', 'nullable', 'integer'],
            'repo_url' => ['sometimes', 'nullable', 'string'],
            'token' => ['sometimes', 'nullable', 'string'],
            'branch' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
