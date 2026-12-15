<?php

namespace App\Http\Controllers\Auth;

use App\Support\AccountEmail;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyNewPasswordController;

/**
 * POST /api/reset-password – Fortify's reset, with the fields checked as
 * strings first (the broker's `Hash::check()` needs strings).
 *
 * A signed-in session is refused with a JSON 422 on `email`: a `guest` redirect
 * reads as success in the Client Area, and running the reset would renew the
 * session's remember-me cookie for the reset account.
 */
final class NewPasswordController extends FortifyNewPasswordController
{
    public const string SIGNED_IN_MESSAGE = 'You are signed in. Sign out, then open the reset link again.';

    public function store(Request $request): Responsable
    {
        if ($request->user() !== null) {
            throw ValidationException::withMessages([Fortify::email() => [self::SIGNED_IN_MESSAGE]]);
        }
        $request->validate([
            'token' => 'required|string',
            Fortify::email() => 'required|string|email',
            'password' => 'required|string',
        ]);
        // The account's address as login finds it, whatever its case.
        $request->merge([Fortify::email() => AccountEmail::stored($request->input(Fortify::email()))]);

        return parent::store($request);
    }
}
