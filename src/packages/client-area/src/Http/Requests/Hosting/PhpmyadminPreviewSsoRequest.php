<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /server-accounts/{id}/mysql/phpmyadmin-preview-sso-url – validated as
 * {@see PhpmyadminSsoRequest}: the same token opens all of the project's
 * databases, so a `database` is refused. The CA sends `database_id` for a
 * Plesk account and the Engine token call ignores it.
 */
final class PhpmyadminPreviewSsoRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'database_id' => ['nullable'],
            'database' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'database.prohibited' => PhpmyadminSsoRequest::DATABASE_REFUSED,
        ];
    }
}
