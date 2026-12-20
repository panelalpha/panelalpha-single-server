<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\LoginResult;
use App\Services\Auth\SocialLoginService;
use App\Support\HomePayload;
use App\Support\SocialProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Social login.
 *
 * `GET /auth/{provider}/redirect-url` returns the Socialite URL, with an OAuth
 * `state` kept in the browser's session; `POST /auth/{provider}/callback` is the
 * CA's XHR after the browser lands back. Both are public, as in the 1.x panel;
 * an unknown or unconfigured provider is 404.
 *
 * The callback never signs in a foreign provider identity: it answers the
 * `account_already_exists` 422 the CA keys on
 * (packages/client-area/src/views/SocialLogin.vue:58). The other refusals
 * (`registration_closed`, `no_email`, `two_factor_enabled`) have the same shape
 * with their own `error_type`; a provider failure keeps the generic key-0 message.
 */
final class SocialAuthController extends Controller
{
    /** 1.x `api/messages.invalid_response` text (key 0). */
    private const INVALID_RESPONSE = 'Something went wrong. Please try again later.';

    /** 1.x `api/custom_validation.account_already_exists`. */
    private const ACCOUNT_EXISTS = 'Account Already Exists';

    /**
     * The CA cannot finish a 2FA challenge after a provider login (SocialLogin.vue
     * has no two-factor branch), so the login is refused with a 422.
     */
    private const TWO_FACTOR_ENABLED = 'Two-factor authentication is enabled – sign in with your password.';

    private const REGISTRATION_CLOSED = 'Sign-up is closed. Ask the administrator for an account.';

    private const NO_EMAIL = 'Your account with this provider gives no confirmed e-mail address.';

    /** A call without the browser's session (curl, a script): the callback could not check its `state`. */
    private const NO_SESSION = 'Start the sign-in from the login page in your browser.';

    /** The callback's `state` is not the one this browser was given: it did not start this sign-in. */
    private const INVALID_STATE = 'This sign-in was not started in this browser. Start it again from the login page.';

    public function __construct(
        private readonly SocialLoginService $social,
        private readonly HomePayload $home,
    ) {}

    public function redirectUrl(Request $request, string $provider): JsonResponse
    {
        if (! SocialProviders::isEnabled($provider)) {
            abort(404, 'Not found');
        }
        if (! $request->hasSession()) {
            throw ValidationException::withMessages([self::NO_SESSION]);
        }

        // Outside the `try`: a refused plan is a 422 on `plan_id`, not the generic provider error.
        $this->social->rememberSignUpPlan($request);

        try {
            $url = $this->social->redirectUrl($provider, $request);
        } catch (Throwable $e) {
            // Bad provider credentials are configuration, not a panel bug; the
            // CA shows the generic error.
            report($e);

            throw ValidationException::withMessages([self::INVALID_RESPONSE]);
        }

        return response()->json(['data' => ['url' => $url]]);
    }

    public function callback(Request $request, string $provider): JsonResponse
    {
        if (! SocialProviders::isEnabled($provider)) {
            abort(404, 'Not found');
        }

        try {
            $result = $this->social->callback($provider, $request);
        } catch (HttpExceptionInterface $e) {
            // The service aborts 404 when no panel user exists; keep its status
            // instead of folding it into the generic provider error.
            throw $e;
        } catch (InvalidStateException) {
            // Someone else's code, or a callback replayed: no provider error to report.
            return $this->refusal('invalid_state', self::INVALID_STATE);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([self::INVALID_RESPONSE]);
        }

        return match ($result->status) {
            // The 1.x raw 422: the CA checks `error_type`
            // (SocialLogin.vue:58) and the numeric error key 0.
            LoginResult::ACCOUNT_EXISTS => response()->json([
                'error_type' => 'account_already_exists',
                'errors' => [[self::ACCOUNT_EXISTS, self::ACCOUNT_EXISTS]],
            ], 422),
            // A 2FA user is refused: no session, no challenge.
            LoginResult::TWO_FACTOR_REFUSED => $this->refusal('two_factor_enabled', self::TWO_FACTOR_ENABLED),
            LoginResult::REGISTRATION_CLOSED => $this->refusal('registration_closed', self::REGISTRATION_CLOSED),
            LoginResult::NO_EMAIL => $this->refusal('no_email', self::NO_EMAIL),
            default => response()->json($this->home->build($result->user)),
        };
    }

    private function refusal(string $errorType, string $text): JsonResponse
    {
        return response()->json([
            'error_type' => $errorType,
            'errors' => [[$text, $text]],
        ], 422);
    }
}
