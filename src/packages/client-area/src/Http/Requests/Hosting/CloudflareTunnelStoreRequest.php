<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Hosting\DomainValidation;

/**
 * POST /projects/{application}/cloudflare-tunnel/tunnels – a public hostname
 * in a Cloudflare zone the project's token controls, put in front of one of
 * the project's domains.
 */
final class CloudflareTunnelStoreRequest extends FormRequest
{
    private const string HOSTNAME = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+'.DomainValidation::TLD.'$/i';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', 'max:255', 'regex:'.self::HOSTNAME],
            'hostname' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME],
        ];
    }
}
