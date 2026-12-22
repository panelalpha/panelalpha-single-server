<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * POST/DELETE /projects/{id}/labels – labels are identified by title. A label
 * whose title shows nothing goes on no project, but still comes off one.
 */
final class ProjectLabelRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255', ...($this->isMethod('DELETE') ? [] : [new VisibleName])],
        ];
    }
}
