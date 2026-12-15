<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /server-accounts/{id}/ftp-accounts – the old FtpAccountStoreRequest
 * rules, aligned with the Engine's FtpAccountStoreRequest.
 */
final class FtpAccountStoreRequest extends FormRequest
{
    /**
     * A password with a control character (newline, tab, CR) cannot work: the
     * Engine fails on a newline, and no FTP login matches a tab or CR.
     */
    public const CONTROL_CHARACTER = '/[\x00-\x1f\x7f]/';

    public const NO_CONTROL_CHARACTERS = 'not_regex:'.self::CONTROL_CHARACTER;

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => self::refuseNoLimitedQuota($this, $validator)];
    }

    /**
     * An account sent as not unlimited needs a quota of at least 1 MB: the
     * Engine reads a missing quota and 0 as "no quota of its own", i.e.
     * unlimited. A quota sent without `unlimited_quota` asks for a limited
     * account too.
     */
    public static function refuseNoLimitedQuota(FormRequest $request, Validator $validator): void
    {
        $errors = $validator->errors();
        $limited = $request->has('unlimited_quota') || $request->has('quota');
        if (! $limited || $request->boolean('unlimited_quota') || $errors->has('unlimited_quota') || $errors->has('quota')) {
            return;
        }
        $quota = $request->input('quota');
        if ($quota === null || $quota === '') {
            $errors->add('quota', (string) __('validation.required', ['attribute' => 'quota']));
        } elseif (is_numeric($quota) && (int) $quota < 1) {
            $errors->add('quota', (string) __('validation.min.numeric', ['attribute' => 'quota', 'min' => 1]));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user' => ['required', 'string', 'not_regex:/@/', 'max:32'],
            // Optional: the Add FTP Account dialog sends no domain when the project has one; a missing domain means the
            // project's main domain (ServerAccountService::createFtpAccount).
            'domain' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', self::NO_CONTROL_CHARACTERS],
            'directory' => ['nullable', 'string', 'max:4096'],
            'unlimited_quota' => ['sometimes', 'boolean'],
            // `numeric` first: `integer` alone takes a JSON `true` as 1 (MB).
            'quota' => ['nullable', 'numeric', 'integer', 'min:0'],
        ];
    }
}
