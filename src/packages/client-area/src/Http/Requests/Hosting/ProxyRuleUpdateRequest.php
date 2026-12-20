<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /services/{id}/proxy-rules/{ruleId} – only the upstream target and the
 * enabled flag can change (the old ProxyRuleController update). The Engine
 * keeps a rule's transport and listen address once it is created, so a
 * request that names them is refused rather than answered with the rule
 * unchanged.
 */
final class ProxyRuleUpdateRequest extends FormRequest
{
    /** @var list<string> */
    public const array FIXED_FIELDS = ['transport', 'listen_ip', 'listen_port'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...array_fill_keys(self::FIXED_FIELDS, ['prohibited']),
            'upstream_host' => ['required', 'string', 'max:255'],
            'upstream_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'upstream_protocol' => ['nullable', 'string', 'in:http,https'],
            'enabled' => ['sometimes', 'boolean'],
            // Part of the update contract so the panel validates it against the
            // derived application (the CA does not send it on edit; a client
            // that does gets the same 422 as on create). The Engine's PUT does
            // not accept it, so the service never forwards it.
            'server_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prohibited' => 'The :attribute of a rule cannot be changed. Delete the rule and create it again.',
        ];
    }
}
