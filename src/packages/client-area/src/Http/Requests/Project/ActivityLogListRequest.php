<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Activity\ActivityLogService;

/**
 * GET /projects/{id}/logs – the CA activity-log query.
 */
final class ActivityLogListRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Only sortable columns: `meta` echoes the column the list is sorted by.
            'sort_by' => ['nullable', 'string', Rule::in(array_keys(ActivityLogService::SORTABLE))],
            'sort_dir' => ['nullable', 'string', 'in:asc,desc'],
            'search_term' => ['nullable', 'string', 'max:255'],
        ];
    }
}
