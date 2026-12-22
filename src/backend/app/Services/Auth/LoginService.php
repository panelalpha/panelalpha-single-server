<?php

namespace App\Services\Auth;

use App\Services\Account\DeviceService;
use App\Support\AccountEmail;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\Contracts\ClientAreaSignOut;
use PanelAlpha\ClientArea\Contracts\LoginPasswordSetup;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Support\AccountSwitch;
use PanelAlpha\ClientArea\Support\PendingTwoFactorSignIn;

/**
 * The Client Area login flow (/login).
 *
 * Two steps, as in 1.x: `{email}` alone answers "use_password", then
 * `{email, password}` either authenticates, starts the two-factor challenge
 * (stashing the user where Fortify's challenge route reads it), or fails validation.
 *
 * A user found is first offered the edition's set-password step
 * (`LoginPasswordSetup`, for the paid sign-up's passwordless user; none in
 * Community), whose answer replaces the password step.
 */
final class LoginService
{
    /** The answer of a request that arrived without the session it needs. */
    public const SESSION_EXPIRED_MESSAGE = 'Your session has expired. Refresh the page and try again.';

    /**
     * The activity entry of a wrong password for an existing account, with the
     * address it came from and never what was typed, so password guessing is visible.
     */
    public const FAILED_ACTION = 'user.login_failed';

    public function __construct(
        private readonly StatefulGuard $guard,
        private readonly DeviceService $devices,
        private readonly LoginPasswordSetup $passwordSetup,
        private readonly ClientAreaSignOut $signOut,
        private readonly FreeEditionAccounts $accounts,
    ) {}

    /**
     * @throws ValidationException wrong credentials
     */
    public function attempt(Request $request, string $email, ?string $password, bool $remember): LoginResult
    {
        // Sanctum only starts a session for a request from a stateful origin
        // (Origin/Referer); a stateless login has no session store, so it gets
        // the CA's 422 shape.
        if (! $request->hasSession()) {
            throw ValidationException::withMessages([
                'email' => [self::SESSION_EXPIRED_MESSAGE],
            ]);
        }

        $user = AccountEmail::account($email);

        if ($user === null) {
            if ($password === null || $password === '') {
                return LoginResult::usePassword();
            }

            throw ValidationException::withMessages(['email' => ['These credentials do not match our records.']]);
        }

        $setup = $this->passwordSetup->answer($request, $user, $password);
        if ($setup !== null) {
            return LoginResult::passwordSetup($setup);
        }

        if ($password === null || $password === '') {
            return LoginResult::usePassword();
        }

        if (! Hash::check($password, $user->password)) {
            app(RequestActivity::class)->record($request, self::FAILED_ACTION, $user->getKey(), null, null);

            throw ValidationException::withMessages(['email' => ['These credentials do not match our records.']]);
        }

        // After the password, so only the account's holder learns it is
        // inactive; before the 2FA step, which would sign it in.
        $inactive = $this->accounts->refusal($user->getKey());
        if ($inactive !== null) {
            throw ValidationException::withMessages(['email' => [$inactive]]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            PendingTwoFactorSignIn::start($request->session(), $user, $remember);

            return LoginResult::twoFactor();
        }

        AccountSwitch::to($user, $request, $this->guard);
        $this->guard->login($user, $remember);
        $request->session()->regenerate();
        // A fresh password login counts as a confirmation, so
        // the CA's automatic recovery-code regeneration after a recovery-code
        // login keeps working once `require_password_for_2fa` is on.
        /** @var \Illuminate\Session\Store $session */
        $session = $request->session();
        $session->passwordConfirmed();

        // Record `last_login` on the device the CA lists.
        $this->devices->touch($user, $request);

        return LoginResult::authenticated($user);
    }

    public function logout(Request $request): void
    {
        $this->signOut->signOut($request, $this->guard);
    }
}
