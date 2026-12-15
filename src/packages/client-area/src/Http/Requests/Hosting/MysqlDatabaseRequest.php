<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /server-accounts/{id}/mysql/databases – the old DatabaseStoreRequest
 * rules (the Engine appends the project's DB prefix itself).
 */
final class MysqlDatabaseRequest extends FormRequest
{
    /** A MySQL database or user name as the Engine takes it. */
    public const string NAME_PATTERN = '/^[A-Za-z_-][A-Za-z0-9_-]*$/';

    /** The database name of a create and a rename. */
    public const array NAME_RULES = ['required', 'string', 'regex:'.self::NAME_PATTERN, 'min:1', 'max:64'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => self::NAME_RULES,
        ];
    }
}
