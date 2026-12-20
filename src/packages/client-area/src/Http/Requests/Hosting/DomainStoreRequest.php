<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Support\DomainName;

/**
 * POST /server-accounts/{id}/domains – the old ServerAccount\DomainStoreRequest.
 * The Engine supports addon and sub domains (aliases are managed on an existing
 * domain, not created standalone in single-server).
 */
final class DomainStoreRequest extends FormRequest
{
    /** The longest addon domain whose `www.` alias still fits DomainValidation::NAME (229). */
    private const int MAX_WITH_WWW_ALIAS = 225;

    /**
     * `subdomain` is the Engine's documented name for its `sub` type, so a client sending it is not refused.
     * The names are the lower-case ones the Engine stores, so the DNS zone and e-mail domain made for the new
     * domain carry the name its delete looks for.
     */
    protected function prepareForValidation(): void
    {
        if ($this->input('type') === 'subdomain') {
            $this->merge(['type' => 'sub']);
        }
        foreach (['domain', 'parent_domain'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => DomainName::of($this->string($field)->value())]);
            }
        }
    }

    /** The panel adds `www.<domain>` to an addon domain that does not start with `www.` itself. */
    private function getsWwwAlias(): bool
    {
        $domain = $this->input('domain');

        return $this->input('type') === 'addon'
            && is_string($domain)
            && ! str_starts_with($domain, 'www.');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $domainRegex = DomainValidation::NAME;

        return [
            // An addon domain gets its `www.` alias (AddonDomain), which must fit the 229-character
            // name too: the longest such domain is 225, refused on `domain`, not on an alias the
            // request never sent.
            'domain' => ['required', 'string', 'max:'.($this->getsWwwAlias() ? self::MAX_WITH_WWW_ALIAS : 255), 'regex:'.$domainRegex],
            'parent_domain' => ['nullable', 'string', 'max:255', 'regex:'.$domainRegex],
            'type' => ['required', 'string', Rule::in(['addon', 'sub'])],
            'no_ssl' => ['sometimes', 'boolean'],
            // `list`: an object's values would replace the alias list and drop `www.`.
            'aliases' => ['sometimes', 'array', 'list'],
            'aliases.*' => ['nullable', 'string'],
        ];
    }
}
