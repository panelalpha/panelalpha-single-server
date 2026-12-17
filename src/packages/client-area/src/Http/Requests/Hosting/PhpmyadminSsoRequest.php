<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /server-accounts/{id}/mysql/phpmyadmin-sso-url. The Engine's token
 * signs in as the project's database user and opens all of its databases; it
 * takes no database, so a `database` is refused rather than silently ignored.
 * `database_id` is the id of the database the user chose, as the database
 * list gave it: the CA sends it for a Plesk account only, whose phpMyAdmin
 * opens one database. It is passed on with the token request; a server that
 * opens all databases ignores it.
 */
final class PhpmyadminSsoRequest extends FormRequest
{
    public const string DATABASE_REFUSED = 'The phpMyAdmin link opens all of the project\'s databases; it cannot be limited to one, so leave out `database`.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'database_id' => ['nullable', 'integer', 'min:1'],
            'database' => ['prohibited'],
        ];
    }

    /** The chosen database's id, or null when none was chosen. */
    public function databaseId(): ?int
    {
        $id = $this->validated('database_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'database.prohibited' => self::DATABASE_REFUSED,
        ];
    }
}
