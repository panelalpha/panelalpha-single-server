<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /server-accounts/{id}/mysql/phpmyadmin-sso-url. The Engine's token
 * signs in as the project's database user and opens all of its databases; it
 * takes no database, so a `database` is refused rather than silently ignored.
 * `database_id` stays as the old controller took it: the CA sends it for a
 * Plesk account only.
 */
final class PhpmyadminSsoRequest extends FormRequest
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
            'database.prohibited' => 'The phpMyAdmin link opens all of the project\'s databases; it cannot be limited to one, so leave out `database`.',
        ];
    }
}
