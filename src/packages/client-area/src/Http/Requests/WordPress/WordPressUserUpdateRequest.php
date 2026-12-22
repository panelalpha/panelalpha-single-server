<?php

namespace PanelAlpha\ClientArea\Http\Requests\WordPress;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /projects/{application}/wordpress/users/{user} – the old
 * `Requests/User/Instance/Wordpress/UserUpdateRequest` rules. `username` is
 * kept so that a changed login is refused, not dropped
 * ({@see \PanelAlpha\ClientArea\Projects\WordPressService::updateUser()}).
 */
final class WordPressUserUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:'.WordPressUserRequest::EMAIL_MAX],
            'display_name' => ['required', 'string', 'max:'.WordPressUserRequest::DISPLAY_NAME_MAX, WordPressUserRequest::displayNameText()],
            'role' => ['required', 'in:'.WordPressUserRequest::ROLES],
            // No strength rule, as in the old panel: Password::defaults() applies to
            // create only. An empty value keeps the current password: the CA
            // sends `''` (tooltip `field.passwordLeaveEmpty`), which Laravel
            // turns into null, and the service then omits the field.
            'password' => ['nullable', 'string', 'max:255'],
        ];
    }
}
