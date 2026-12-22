<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Http\Requests\NotBoolean;

/**
 * Auto-update toggles – the CA sends all three fields on every change
 * (AutoUpdates.vue:156-158, 177-179, 197-199); the old
 * `ToggleAutoUpdateRequest` required each of them.
 *
 * Laravel's `integer` and `in` read `true` as 1 while the service would read
 * it as 0, so a boolean is refused.
 */
final class AutoUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $notBoolean = new NotBoolean;

        return [
            'auto_update' => ['required', $notBoolean, 'integer', 'in:0,1,2'],
            'auto_update_plugins' => ['required', $notBoolean, 'integer', 'in:0,1'],
            'auto_update_themes' => ['required', $notBoolean, 'integer', 'in:0,1'],
        ];
    }
}
