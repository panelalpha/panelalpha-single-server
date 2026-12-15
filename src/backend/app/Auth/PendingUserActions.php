<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\Contracts\ActingAdmin;
use PanelAlpha\ClientArea\Contracts\UserActionGate;

/**
 * What a signed-in user must do before the panel answers anything else (as the
 * 1.x `EnforceUserActionMiddleware`):
 *
 * - a user whose password the admin made them change
 *   (`password_change_required`) may only change it;
 * - a user whose admin-forced 2FA deadline passed
 *   ({@see User::twoFactorAuthRequired()}) may only set up 2FA (the password
 *   confirmation the 2FA routes ask for included).
 *
 * An admin acting as the user and an SSO sign-in are never held. The user API
 * and MCP (no request route) are held without an exception.
 *
 * Before all of that, an account a paid edition left behind on a panel without
 * an Admin Area ({@see FreeEditionAccounts}) is refused everywhere: its session
 * or key would otherwise reach the owner's whole server.
 */
final class PendingUserActions implements UserActionGate
{
    public const string CHANGE_PASSWORD = 'Access denied. Please change your password.';

    public const string ENABLE_TWO_FACTOR = 'Access denied. Please enable Two-Factor Authentication.';

    /** 1.x `PASSWORD_CHANGE_ALLOWED_ROUTES`. */
    private const array PASSWORD_ROUTES = ['user-password.update'];

    /** 1.x `TWO_FACTOR_AUTH_ALLOWED_ROUTES`, with its password confirmation. */
    private const array TWO_FACTOR_ROUTES = [
        'two-factor.enable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.confirm',
        'password.confirm',
        'password.confirmed-status',
    ];

    public function __construct(
        private readonly ActingAdmin $actingAdmin,
        private readonly FreeEditionAccounts $accounts,
    ) {}

    public function refusal(Authenticatable $user, ?Request $request = null): ?string
    {
        if (! $user instanceof User) {
            return null;
        }

        $inactive = $this->accounts->refusal($user->getKey());
        if ($inactive !== null) {
            return $inactive;
        }

        if ($request !== null && $this->exempt($request)) {
            return null;
        }

        $route = $request?->route()?->getName();

        if ((bool) $user->password_change_required) {
            return in_array($route, self::PASSWORD_ROUTES, true) ? null : self::CHANGE_PASSWORD;
        }

        if ($user->twoFactorAuthRequired()) {
            return in_array($route, self::TWO_FACTOR_ROUTES, true) ? null : self::ENABLE_TWO_FACTOR;
        }

        return null;
    }

    /**
     * An admin signed in to the session, or an SSO sign-in.
     */
    private function exempt(Request $request): bool
    {
        if ($this->actingAdmin->of($request) !== null) {
            return true;
        }

        return $request->hasSession() && $request->session()->get('user_sso_login') === true;
    }
}
