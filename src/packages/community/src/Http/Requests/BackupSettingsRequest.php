<?php

namespace PanelAlpha\Community\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Http\Requests\NotBoolean;

/**
 * The defaults for new projects' automatic backups. Hour and days are UTC.
 */
class BackupSettingsRequest extends FormRequest
{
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
            'auto_enable' => ['required', 'boolean'],
            'frequency' => ['required', 'string', Rule::in(['daily', 'weekly', 'monthly'])],
            'hour' => ['required', new NotBoolean, 'integer', 'between:0,23'],
            'day_of_week' => ['required', new NotBoolean, 'integer', 'between:0,6'],
            'day_of_month' => ['required', new NotBoolean, 'integer', 'between:1,28'],
            'keep_last' => ['required', new NotBoolean, 'integer', 'between:1,365'],
        ];
    }
}
