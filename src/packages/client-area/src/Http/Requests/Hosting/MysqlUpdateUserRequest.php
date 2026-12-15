<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /server-accounts/{id}/mysql/users/{name} – the old mysql user update
 * (rename and/or password change).
 */
final class MysqlUpdateUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'regex:'.MysqlDatabaseRequest::NAME_PATTERN, 'min:1', 'max:'.MysqlUserRequest::NAME_MAX_LENGTH],
            // A rename keeps the password when it is left empty; with no name an empty password changes nothing.
            'password' => ['required_without:name', 'nullable', 'string', 'min:8', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.max' => 'Username must be at most '.MysqlUserRequest::NAME_MAX_LENGTH.' characters long',
            'password.required_without' => 'Enter a new password.',
        ];
    }
}
