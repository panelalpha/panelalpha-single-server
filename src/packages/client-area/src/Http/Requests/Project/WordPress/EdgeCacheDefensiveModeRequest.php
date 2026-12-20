<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The Edge Cache defensive mode switch: the CA sends `{status, ttl}`, `ttl`
 * the seconds it stays on (old `EdgeCacheController::updateDefensiveMode`).
 * The old panel took any integer; a `ttl` below one second would end in the
 * past, so it is refused.
 */
final class EdgeCacheDefensiveModeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'boolean'],
            'ttl' => ['required_if:status,true,1', 'nullable', 'integer', 'min:1'],
        ];
    }
}
