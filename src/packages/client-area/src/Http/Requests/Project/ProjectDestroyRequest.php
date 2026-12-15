<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;

/**
 * DELETE /projects/{id}. Deleting a project removes its files and databases on
 * the Engine, which has no keep option, so only the dialog's final
 * confirmation is required. The old `remove_data`/`remove_database` options
 * are not read: API callers written for them may still send them, so any value
 * is accepted and the data goes with the project either way.
 */
final class ProjectDestroyRequest extends FormRequest
{
    private const REFUSAL = 'Deleting a project also deletes its files and databases; ';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirm' => ['required', 'accepted'],
            'defer_while_busy' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.required' => self::REFUSAL.'the removal confirmation must be accepted.',
            'confirm.accepted' => self::REFUSAL.'the removal confirmation must be accepted.',
        ];
    }
}
