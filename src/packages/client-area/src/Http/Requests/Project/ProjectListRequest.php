<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Projects\ProjectListService;

/**
 * GET /projects – the CA list query (Instances.js:57).
 */
final class ProjectListRequest extends FormRequest
{
    /** The last page a list may ask for: 100 a page past it still fits an integer offset. */
    public const int MAX_PAGE = 1_000_000_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Capped so the page's offset ((page - 1) * per_page) stays an
            // integer.
            'page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Refused like an unknown `sort_dir`, not ignored (old Controller::getOrderBy()).
            'sort_by' => ['nullable', 'string', Rule::in(ProjectListService::SORTABLE)],
            'sort_dir' => ['nullable', 'string', 'in:asc,desc'],
            'search_term' => ['nullable', 'string', 'max:255'],
            // The CA sends `labels=Prod,Staging` and the selected server account id.
            'labels' => ['nullable', 'string'],
            'server_account_id' => ['nullable', 'integer'],
        ];
    }
}
