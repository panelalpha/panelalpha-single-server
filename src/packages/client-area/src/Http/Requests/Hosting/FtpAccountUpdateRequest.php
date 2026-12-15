<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PUT /server-accounts/{id}/ftp-accounts/{user} – the old FtpAccountUpdateRequest.
 */
final class FtpAccountUpdateRequest extends FormRequest
{
    /**
     * A new password with a control character is refused as on create
     * ({@see FtpAccountStoreRequest::NO_CONTROL_CHARACTERS}), and so is a
     * limited account with no quota ({@see FtpAccountStoreRequest::refuseNoLimitedQuota()}).
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $password = $this->input('password');
            if (is_string($password) && preg_match(FtpAccountStoreRequest::CONTROL_CHARACTER, $password) === 1) {
                $validator->errors()->add('password', (string) __('validation.not_regex', ['attribute' => 'password']));
            }
            FtpAccountStoreRequest::refuseNoLimitedQuota($this, $validator);
        }];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // An empty password changes nothing, so it is not enough on its own.
            'password' => ['required_without_all:quota,unlimited_quota', 'nullable', 'string', 'min:8', 'max:255'],
            'unlimited_quota' => ['sometimes', 'boolean'],
            // `numeric` first: `integer` alone takes a JSON `true` as 1 (MB).
            'quota' => ['nullable', 'numeric', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required_without_all' => 'Enter a new password.',
        ];
    }
}
