<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\EnableTwoFactorAuthentication;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Auth\AccountSecurityActivity;
use App\Http\Requests\TwoFactorChallengeRequest;
use App\Http\Responses\PasswordResetRefusedResponse;
use App\Http\Responses\TwoFactorCodeRefusedResponse;
use App\Models\User;
use App\Services\Account\DeviceService;
use App\Services\Auth\FortifyTwoFactorCodes;
use App\Services\Auth\UserGeneratedPasswords;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Contracts\PasswordUpdateResponse;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Laravel\Fortify\Contracts\TwoFactorDisabledResponse;
use Laravel\Fortify\Contracts\TwoFactorEnabledResponse;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;
use PanelAlpha\ClientArea\Contracts\TwoFactorCodes;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Wires Fortify into the Client Area.
 *
 * Fortify's own routes are ignored: its 2FA endpoints under `/user/…` collide
 * with `PUT /api/user/password`, so routes/api.php registers the 1.x paths.
 * Response and action bindings make Fortify's controllers answer as 1.x did.
 */
class FortifyServiceProvider extends ServiceProvider
{
    /** Two-factor codes a minute for one account from one address. */
    public const int TWO_FACTOR_CODES_PER_ADDRESS = 5;

    /** Two-factor codes a minute for one account from all addresses together. */
    public const int TWO_FACTOR_CODES_PER_ACCOUNT = 15;

    public function register(): void
    {
        Fortify::ignoreRoutes();

        $this->app->bind(ResetsUserPasswords::class, ResetUserPassword::class);
        $this->app->bind(UpdatesUserPasswords::class, UpdateUserPassword::class);
        // The confirm endpoint injects the action directly, so the binding is
        // what swaps its validation message (see the class).
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
        $this->app->bind(FortifyDisableTwoFactorAuthentication::class, DisableTwoFactorAuthentication::class);
        $this->app->bind(FortifyEnableTwoFactorAuthentication::class, EnableTwoFactorAuthentication::class);
        // An action that asks for the code again (the backup key's recovery file) checks it as the sign-in does.
        $this->app->bind(TwoFactorCodes::class, FortifyTwoFactorCodes::class);
        // The env file gate asks a user with a generated password to set one instead of entering it.
        $this->app->bind(GeneratedPasswords::class, UserGeneratedPasswords::class);
        // A secret sealed with an application key that changed since is refused with a 422 that says
        // how to get back in, not a 500 (the Client and Admin Area challenge alike).
        $this->app->bind(TwoFactorLoginRequest::class, TwoFactorChallengeRequest::class);
    }

    public function boot(): void
    {
        // Login is handled by App\Http\Controllers\AuthController.
        Fortify::loginView(fn () => abort(404));

        $this->registerRateLimiters();
        $this->registerResponseBindings();
        $this->markPasswordConfirmedAfterTwoFactorChallenge();
        AccountSecurityActivity::listen();
        $this->clearForcedTwoFactorOnceConfirmed();
    }

    /**
     * Completing the 2FA challenge proves the password (it came right after
     * `POST /login`), so the session is marked password-confirmed; the CA's
     * recovery-code regeneration right after a recovery-code login needs it.
     */
    private function markPasswordConfirmedAfterTwoFactorChallenge(): void
    {
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, function (ValidTwoFactorAuthenticationCodeProvided $event): void {
            if (request()->hasSession()) {
                /** @var \Illuminate\Session\Store $session */
                $session = request()->session();
                $session->passwordConfirmed();
            }

            // The device login is recorded for the password and the 2FA path
            // alike, for panel users only (not a paid edition's admin).
            if ($event->user instanceof User) {
                app(DeviceService::class)->touch($event->user, request());
                // The sign-in completes here for a user with 2FA: the `user.login`
                // entry (`POST /login` records it without 2FA).
                app(RequestActivity::class)->record(request(), 'user.login', $event->user->getAuthIdentifier(), null, null);
            }
        });
    }

    /**
     * 2FA set up: the admin-forced requirement is met. Only a panel user has
     * it; an admin confirming their own 2FA changes nothing here.
     */
    private function clearForcedTwoFactorOnceConfirmed(): void
    {
        Event::listen(TwoFactorAuthenticationConfirmed::class, function (TwoFactorAuthenticationConfirmed $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['two_factor_required_at' => null, 'forced_two_factor_pending' => false])->save();
            }
        });
    }

    private function registerRateLimiters(): void
    {
        // The CA asks for the password in a second request (`{email}` alone
        // answers `use_password`), so only a submitted password is one of the
        // five attempts; the e-mail step gets its own, looser bucket per IP.
        RateLimiter::for('login', function (Request $request): Limit {
            if ($request->routeIs('login') && ! $request->filled('password')) {
                // The IP comes first so this key cannot equal an `email|ip` one.
                return Limit::perMinute(20)->by(($request->ip() ?? '').'|email-step');
            }

            // Another guest route on this limiter (accept-invitation, sign-up)
            // counts in its own bucket, so it cannot lock the login out.
            $route = $request->routeIs('login') ? '' : ($request->route()?->getName() ?? $request->path()).'|';

            return Limit::perMinute(5)->by(
                $route.mb_strtolower(Payload::string($request->input('email'))).'|'.($request->ip() ?? ''),
            );
        });

        // The reset-link form, 6 a minute per IP in a bucket of its own:
        // `throttle:6,1` would share the per-IP key with `/oauth/token`.
        RateLimiter::for('password-reset-link', fn (Request $request): Limit => Limit::perMinute(6)->by('password-reset-link|'.($request->ip() ?? '')));

        // A signed-in user's own password and e-mail change check the current
        // password, so they get the same bound as `confirm-password` (6/min),
        // per user and route: a held session cannot guess the password at
        // request speed.
        RateLimiter::for('current-password', fn (Request $request): Limit => Limit::perMinute(6)->by(
            Payload::string($request->user()?->getAuthIdentifier()).'|'.($request->route()?->getName() ?? $request->path()),
        ));

        // The social callback has no e-mail to key on and can create
        // accounts, so it is limited per IP.
        RateLimiter::for('social-login', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip() ?? ''));

        // Wrong codes count per challenged account and address, so whoever knows the
        // password cannot lock the owner out from elsewhere; the account's total over
        // all addresses still bounds the guessing. The route name keeps an admin's and
        // a panel user's equal ids apart. A stateless request (no Origin/Referer) has no
        // session at all.
        RateLimiter::for('two-factor', function (Request $request): array {
            $loginId = $request->hasSession() ? Payload::string($request->session()->get('login.id')) : '';
            $ip = $request->ip() ?? '';
            if ($loginId === '') {
                return [Limit::perMinute(self::TWO_FACTOR_CODES_PER_ADDRESS)->by('no-login|'.$ip)];
            }

            $route = $request->route();
            $account = ($route instanceof Route ? (string) $route->getName() : '').'|'.$loginId;

            return [
                Limit::perMinute(self::TWO_FACTOR_CODES_PER_ADDRESS)->by('address|'.$account.'|'.$ip),
                Limit::perMinute(self::TWO_FACTOR_CODES_PER_ACCOUNT)->by('account|'.$account),
            ];
        });
    }

    private function registerResponseBindings(): void
    {
        // Password change success: the CA only checks the 2xx status.
        $this->app->bind(PasswordUpdateResponse::class, fn () => new class implements PasswordUpdateResponse
        {
            public function toResponse($request): JsonResponse
            {
                return new JsonResponse(['success' => true]);
            }
        });

        // A refused reset (an unknown address or a bad token) gets one answer, so
        // the form cannot tell which addresses have an account.
        $this->app->bind(FailedPasswordResetResponse::class, PasswordResetRefusedResponse::class);

        // A wrong 2FA code answers the same words the My Account dialog shows.
        $this->app->bind(FailedTwoFactorLoginResponse::class, TwoFactorCodeRefusedResponse::class);

        // Password confirmation success: 200 (Fortify's default is 201), the
        // 1.x panel's plain success; the CA retries the original request on any 2xx.
        $this->app->bind(PasswordConfirmedResponse::class, fn () => new class implements PasswordConfirmedResponse
        {
            public function toResponse($request): JsonResponse
            {
                return new JsonResponse('', 200);
            }
        });

        // Enabling/confirming/disabling 2FA regenerates the session.
        $this->app->bind(TwoFactorEnabledResponse::class, fn () => new class implements TwoFactorEnabledResponse
        {
            public function toResponse($request): JsonResponse
            {
                $request->session()->regenerate();

                return new JsonResponse('', 200);
            }
        });
        $this->app->bind(TwoFactorConfirmedResponse::class, fn () => new class implements TwoFactorConfirmedResponse
        {
            public function toResponse($request): JsonResponse
            {
                $request->session()->regenerate();

                return new JsonResponse('', 200);
            }
        });
        $this->app->bind(TwoFactorDisabledResponse::class, fn () => new class implements TwoFactorDisabledResponse
        {
            public function toResponse($request): JsonResponse
            {
                $request->session()->regenerate();

                return new JsonResponse('', 200);
            }
        });
    }
}
