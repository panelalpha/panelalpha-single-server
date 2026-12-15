<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * POST /server-accounts/{id}/sftp-accounts – the old SftpAccountRequest rules,
 * aligned with the Engine's SftpAccountStoreRequest.
 */
final class SftpAccountStoreRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The service prefixes the username.
            'username' => ['required', 'string', 'max:32', 'regex:/^[a-zA-Z0-9_]+$/'],
            ...self::credentialRules(),
        ];
    }

    /**
     * The CA sends `type` (password | public_key); the service maps it to the
     * Engine's `auth_method`. Only the credential the chosen `type` uses is
     * validated and required, the other one is left out (the old request
     * nulled it); the password follows `Password::defaults()`.
     *
     * @return array<string, list<mixed>>
     */
    public static function credentialRules(): array
    {
        return [
            'type' => ['required', 'string', 'in:password,public_key'],
            'password' => ['exclude_unless:type,password', 'required_if:type,password', 'nullable', 'string', Password::defaults(), FtpAccountStoreRequest::NO_CONTROL_CHARACTERS],
            'public_key' => ['exclude_unless:type,public_key', 'required_if:type,public_key', 'nullable', 'string', 'max:4096', new SshPublicKey],
        ];
    }
}
