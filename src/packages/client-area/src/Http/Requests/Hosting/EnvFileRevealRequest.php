<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /server-accounts/{id}/{instances|projects}/{instanceId}/env-file/reveal
 * – one variable of the file: its name and which of the lines with that name
 * (0-based, for a file that defines a name twice).
 */
final class EnvFileRevealRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:1024'],
            'key' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/'],
            'occurrence' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
