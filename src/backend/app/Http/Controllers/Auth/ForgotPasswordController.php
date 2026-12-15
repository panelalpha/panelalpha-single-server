<?php

namespace App\Http\Controllers\Auth;

use App\Http\Responses\PasswordResetLinkSentResponse;
use App\Mail\PanelMailDelivery;
use App\Support\AccountEmail;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * POST /forgot-password.
 *
 * An authenticated session gets a JSON 422 on `email` that says to sign out
 * first, without a mail (a `guest` redirect would be a lost response to the
 * Client Area).
 *
 * Every well-formed address gets one answer, whatever the broker reports, so
 * the form cannot tell whether an account exists; the broker still runs (and
 * throttles) for a guest. A panel that cannot send mail (the `log` mailer)
 * answers a 422 on `email` instead, for every address, and stores no token.
 */
final class ForgotPasswordController extends FortifyPasswordResetLinkController
{
    public const string SIGNED_IN_MESSAGE = 'You are signed in. Sign out, then ask for the reset link again.';

    public const string NO_MAIL_MESSAGE = 'This panel cannot send e-mail yet, so no reset link was sent. Ask the panel administrator to reset your password.';

    /**
     * @throws ValidationException
     */
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        if ($request->user() === null) {
            if (! PanelMailDelivery::possible()) {
                throw ValidationException::withMessages([Fortify::email() => [self::NO_MAIL_MESSAGE]]);
            }
            // The account's address as login finds it, whatever its case.
            try {
                $this->broker()->sendResetLink([Fortify::email() => AccountEmail::stored($request->input(Fortify::email()))]);
            } catch (UniqueConstraintViolationException) {
                // The broker's delete-and-insert of the token row is not atomic: a
                // parallel request (a double click) won the insert and sends the
                // link, so this one gives the same answer.
            }

            return new PasswordResetLinkSentResponse();
        }

        throw ValidationException::withMessages([Fortify::email() => [self::SIGNED_IN_MESSAGE]]);
    }
}
