<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /projects/{application}/cloudflare-tunnel/token – a Cloudflare API token
 * with Account · Cloudflare Tunnel · Edit, Zone · Zone · Read and
 * Zone · DNS · Edit. The Engine checks it with Cloudflare before storing it.
 */
final class CloudflareTunnelTokenRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255', 'regex:/^\S+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'token.regex' => 'The token must not contain spaces.',
        ];
    }
}
