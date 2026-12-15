<?php

namespace PanelAlpha\ClientArea\Http\Requests\WordPress;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Projects\ProjectSecrets;

/**
 * POST /projects/{application}/secrets/reveal – the one secret to read: a
 * credential the panel masks ({@see ProjectSecrets::isSecret()}).
 */
final class SecretRevealRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:255', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! ProjectSecrets::isSecret($value)) {
                    // Rule::in's message.
                    $fail('The selected secret is invalid.');
                }
            }],
        ];
    }
}
