<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The login's set-password step: a user who signed up without a password is
 * asked for one (`set_password`) instead of the password step, then gets a
 * code by mail (`verify_email`) that `/verify-code` takes to set it, as in the
 * old panel. Community has no sign-up.
 */
interface LoginPasswordSetup
{
    /**
     * The answer that replaces the login's password step for this user, or
     * null to go on as usual.
     *
     * @return array<string, bool>|null
     *
     * @throws ValidationException the chosen password breaks the panel's policy
     */
    public function answer(Request $request, PanelUser $user, ?string $password): ?array;
}
