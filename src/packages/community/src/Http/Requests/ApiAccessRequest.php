<?php

namespace PanelAlpha\Community\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;

/**
 * A change to API access: whether the REST API and MCP are on. Both fields
 * are optional and one left out stays as it is; any other field is ignored.
 */
final class ApiAccessRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rest_enabled' => ['sometimes', 'boolean'],
            'mcp_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The fields given, and only those.
     *
     * @return array{rest_enabled?: bool, mcp_enabled?: bool}
     */
    public function changes(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();
        $changes = [];
        foreach (['rest_enabled', 'mcp_enabled'] as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $this->boolean($field);
            }
        }

        return $changes;
    }
}
