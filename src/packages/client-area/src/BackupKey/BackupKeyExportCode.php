<?php

namespace PanelAlpha\ClientArea\BackupKey;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\TwoFactorCodes;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The second factor of a recovery file export: an account with two-factor
 * authentication sends its authenticator's current code as `code`, on top of
 * the password the export already asks for. Without it, or with a wrong one,
 * the export answers 422 on `code`, and nothing is exported. An account
 * without two-factor authentication sends none.
 *
 * Every attempt goes through the export route's own throttle, so a code is not
 * guessed there faster than a password is.
 */
final class BackupKeyExportCode
{
    public const string FIELD = 'code';

    public function __construct(private readonly TwoFactorCodes $codes) {}

    /**
     * @throws ValidationException
     */
    public function check(Request $request, Authenticatable $account): void
    {
        if (! $this->codes->enabled($account)) {
            return;
        }

        $code = trim(Payload::string($request->input(self::FIELD)));
        if ($code === '') {
            throw ValidationException::withMessages([self::FIELD => [Payload::string(__('client-area::backup_key.export_code_required'))]]);
        }
        if (! $this->codes->valid($account, $code)) {
            throw ValidationException::withMessages([self::FIELD => [Payload::string(__('client-area::backup_key.export_code_invalid'))]]);
        }
    }
}
