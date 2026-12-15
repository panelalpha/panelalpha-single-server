<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /services/{id}/proxy-rules – the old ProxyRuleController rules. An
 * HTTP rule names its domain; a TCP or UDP rule answers on the listen port
 * alone, and the Engine drops a `server_name` it is given (Engine:
 * core/app/Http/Controllers/User/ProxyRuleController.php:132-134).
 */
final class ProxyRuleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'transport' => ['required', 'string', Rule::in(['http', 'tcp', 'udp'])],
            // Every address of the project (the CA sends null). A client's own
            // address goes into the shared proxy config as `listen <ip>:<port>`,
            // and one the host does not hold fails `nginx -t` for every site on
            // it. The Engine checks it too.
            'listen_ip' => ['nullable', 'string', Rule::in(['*'])],
            'listen_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'server_name' => ['required_if:transport,http', 'nullable', 'string', 'max:255'],
            'username' => ['sometimes', 'nullable', 'string'],
            'upstream_host' => ['required', 'string', 'max:255'],
            'upstream_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'upstream_protocol' => ['nullable', 'string', 'in:http,https'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}
