<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The search-engine indexing switch. The CA sends `{status}` (true = indexing on), while the read answers
 * `{disabled}` (true = indexing off). So a caller can send back what it read, the write takes the read's own field
 * too, and the read names `status` beside it.
 */
final class SearchEngineIndexingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required_without:disabled', 'boolean'],
            'disabled' => ['required_without:status', 'boolean'],
        ];
    }

    /** Whether indexing is to be on: `status` when sent, else the inverse of `disabled`. */
    public function indexing(): bool
    {
        $params = $this->validated();

        return array_key_exists('status', $params)
            ? (bool) filter_var($params['status'], FILTER_VALIDATE_BOOLEAN)
            : ! filter_var($params['disabled'], FILTER_VALIDATE_BOOLEAN);
    }
}
