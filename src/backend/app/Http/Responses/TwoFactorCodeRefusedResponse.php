<?php

namespace App\Http\Responses;

use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;

/**
 * The answer of POST /two-factor-challenge when the code is wrong.
 *
 * The same words the My Account dialog shows for a wrong code (and its own
 * message for a wrong backup code) instead of Fortify's stock text.
 */
final class TwoFactorCodeRefusedResponse implements FailedTwoFactorLoginResponse
{
    public const CODE_MESSAGE = 'The entered code is invalid.';

    public const RECOVERY_CODE_MESSAGE = 'The entered backup code is invalid.';

    /**
     * @param  \Illuminate\Http\Request  $request
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function toResponse($request)
    {
        [$key, $message] = $request->filled('recovery_code')
            ? ['recovery_code', self::RECOVERY_CODE_MESSAGE]
            : ['code', self::CODE_MESSAGE];

        if ($request->wantsJson()) {
            throw ValidationException::withMessages([
                $key => [$message],
            ]);
        }

        return redirect()->route('two-factor.login')->withErrors([$key => $message]);
    }
}
