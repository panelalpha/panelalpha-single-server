<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\SocialProviders;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteManager;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\FacebookProvider;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\LinkedInOpenIdProvider;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\SocialIdentity;
use PanelAlpha\ClientArea\Contracts\SocialUserResolution;
use PanelAlpha\ClientArea\Contracts\SocialUserResolver;
use PanelAlpha\ClientArea\Support\AccountSwitch;
use PanelAlpha\ClientArea\Support\Payload;
use RuntimeException;

/**
 * Social login: the OAuth round trip and the host-only steps. Which panel user
 * the provider identity belongs to is decided by the bound
 * {@see SocialUserResolver}: Community's default allows one user and never
 * registers, a paid edition binds a resolver for many users and sign-up.
 *
 * The host asks the resolver `find()` (no writes). A 2FA user is refused before
 * anything is written (the CA cannot finish a 2FA challenge after a provider
 * login); otherwise the host signs in, calls `signedIn()` and writes the
 * `social_auth` link. On `REGISTER` the resolver creates the user first.
 *
 * Google, LinkedIn OpenID and GitHub vouch for the address; Facebook has no
 * verified-email signal, so it never vouches.
 *
 * The callback accepts only an OAuth `state` kept in this browser's session
 * ({@see SocialSignIns}, each used once), so a callback the browser did not start (login CSRF) is
 * refused before the provider is asked.
 */
final class SocialLoginService
{
    /** The Socialite classes of the supported drivers (SocialProviders::SUPPORTED). */
    private const array DRIVER_CLASSES = [
        'google' => GoogleProvider::class,
        'facebook' => FacebookProvider::class,
        'github' => GithubProvider::class,
        'linkedin-openid' => LinkedInOpenIdProvider::class,
    ];

    /** Host-only session key; no package reads it. */
    private const string SIGN_UP_PLAN_KEY = 'social_sign_up_plan_id';

    public function __construct(
        private readonly StatefulGuard $guard,
        private readonly SocialUserResolver $resolver,
    ) {}

    /**
     * Ask the resolver which plan this sign-up is for and keep it for the
     * callback. A null answer removes a plan left by an earlier click, so a
     * login-page click never inherits one.
     *
     * @throws \Illuminate\Validation\ValidationException the edition refuses the plan
     */
    public function rememberSignUpPlan(Request $request): void
    {
        $planId = $this->resolver->signUpPlan($request);

        if (! $request->hasSession()) {
            return;
        }

        if ($planId === null) {
            $request->session()->forget(self::SIGN_UP_PLAN_KEY);

            return;
        }

        $request->session()->put(self::SIGN_UP_PLAN_KEY, $planId);
    }

    public function redirectUrl(string $provider, Request $request): string
    {
        $url = $this->provider($provider, $request)
            ->redirectUrl(SocialProviders::callbackUrl($provider))
            ->redirect()
            ->getTargetUrl();
        SocialSignIns::started($request, $provider, $request->hasSession() ? Payload::int($request->session()->get(self::SIGN_UP_PLAN_KEY)) : null);

        return $url;
    }

    /**
     * The sign-up plan is pulled first, before the provider is asked, so every
     * outcome leaves no plan behind. A sign-in another tab started keeps its own.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException the resolver finds no user and may not register one
     * @throws InvalidStateException the `state` is not the one this browser's session was given
     */
    public function callback(string $provider, Request $request): LoginResult
    {
        $signUpPlan = $request->hasSession() ? Payload::int($request->session()->pull(self::SIGN_UP_PLAN_KEY)) : null;
        $started = SocialSignIns::finish($request, $provider);
        $signUpPlan = $started === null ? $signUpPlan : $started['plan_id'];

        $remote = $this->provider($provider, $request)
            ->redirectUrl(SocialProviders::callbackUrl($provider))
            ->user();

        $providerId = Payload::string($remote->getId());

        if ($providerId === '') {
            return LoginResult::accountExists();
        }

        $identity = $this->identity($provider, $providerId, $remote);
        $user = $this->resolveUser($request, $identity, $signUpPlan);
        if ($user instanceof LoginResult) {
            return $user;
        }

        AccountSwitch::to($user, $request, $this->guard);
        $this->guard->login($user);
        $request->session()->regenerate();

        $this->resolver->signedIn($user, $identity);
        $this->link($user, $provider, $providerId, $remote);

        return LoginResult::authenticated($user);
    }

    private function identity(string $provider, string $providerId, SocialiteUser $remote): SocialIdentity
    {
        $email = $remote->getEmail();
        $email = is_string($email) && trim($email) !== '' ? trim($email) : null;

        return new SocialIdentity(
            $provider,
            $providerId,
            $email,
            $email !== null && $this->emailVerified($provider, $remote),
            Payload::nullableString($remote->getName()),
        );
    }

    /**
     * The panel user the identity signs in as (registered first on
     * `REGISTER`), or the answer that refuses the sign-in.
     */
    private function resolveUser(Request $request, SocialIdentity $identity, ?int $signUpPlan): User|LoginResult
    {
        $resolution = $this->resolver->find($identity);

        if ($resolution->status === SocialUserResolution::REGISTER) {
            try {
                return $this->panelUser($this->resolver->register($request, $identity, $signUpPlan));
            } catch (UniqueConstraintViolationException $e) {
                $resolution = $this->foundAfterLostRace($identity, $e);
            }
        }

        return $this->existingUser($resolution);
    }

    /**
     * A parallel callback for the same new e-mail won; look again, never
     * register twice.
     */
    private function foundAfterLostRace(SocialIdentity $identity, UniqueConstraintViolationException $e): SocialUserResolution
    {
        $resolution = $this->resolver->find($identity);

        if ($resolution->status === SocialUserResolution::REGISTER) {
            throw $e;
        }

        return $resolution;
    }

    /**
     * A 2FA user is refused before anything is persisted, so a refused 2FA
     * login changes no `social_auth` key and starts no session.
     */
    private function existingUser(SocialUserResolution $resolution): User|LoginResult
    {
        switch ($resolution->status) {
            case SocialUserResolution::ACCOUNT_EXISTS:
                return LoginResult::accountExists();
            case SocialUserResolution::REGISTRATION_CLOSED:
                return LoginResult::registrationClosed();
            case SocialUserResolution::NO_EMAIL:
                return LoginResult::noEmail();
        }

        $user = $this->panelUser($resolution->user);

        return $user->hasEnabledTwoFactorAuthentication() ? LoginResult::twoFactorRefused() : $user;
    }

    /**
     * Persists the link only after the session is established: a failed
     * login/session must not half-link the account, so the first-link id is
     * written here, not before the session check. Every other provider's key
     * stays: the `<provider>_user` blob is the only entry this callback rewrites.
     */
    private function link(User $user, string $provider, string $providerId, SocialiteUser $remote): void
    {
        $social = Payload::object($user->getAttribute('social_auth'));

        if (Payload::string($social[$provider.'_id'] ?? null) === '') {
            $social[$provider.'_id'] = $providerId;
        }

        $social[$provider.'_user'] = [
            'id' => $providerId,
            'name' => $remote->getName(),
            'email' => $remote->getEmail(),
            'nickname' => $remote->getNickname(),
            'avatar' => $remote->getAvatar(),
        ];
        $user->setAttribute('social_auth', $social);
        $user->save();
    }

    private function panelUser(?PanelUser $user): User
    {
        if (! $user instanceof User) {
            throw new RuntimeException('The social user resolver must return the panel user model.');
        }

        return $user;
    }

    /**
     * Whether the provider vouches that the address it sent is confirmed.
     */
    private function emailVerified(string $provider, SocialiteUser $remote): bool
    {
        // The CA's `linkedin` slug uses the `linkedin-openid` driver, whose
        // `email_verified` is the vouch (the legacy driver has no such flag).
        // GitHub reads only the primary, verified address; Facebook's
        // `verified` flags the account, not the address, so it never links.
        $raw = $remote instanceof AbstractUser ? $remote->getRaw() : [];

        return match (SocialProviders::driver($provider)) {
            'google' => ($raw['verified_email'] ?? $raw['email_verified'] ?? false) === true,
            'linkedin-openid' => ($raw['email_verified'] ?? false) === true,
            'github' => true,
            default => false,
        };
    }

    /**
     * The Socialite facade types its driver as the `Provider` contract;
     * `redirectUrl()`/`stateless()` live on the OAuth2 base class all built-in
     * drivers extend, so it is narrowed here. The driver gets this request:
     * Socialite caches a driver with the request it was built for, and the
     * `state` lives in this request's session.
     */
    private function provider(string $provider, Request $request): AbstractProvider
    {
        $name = SocialProviders::driver($provider);

        // The panel's own credentials (a paid edition's integrations) build a
        // fresh driver over the configured one, so neither the config nor
        // Socialite's driver cache keeps them once they change.
        $panel = SocialProviders::panelCredentials($provider);
        $manager = app(SocialiteFactory::class);
        $driver = $panel !== null && $manager instanceof SocialiteManager && isset(self::DRIVER_CLASSES[$name])
            ? $manager->buildProvider(self::DRIVER_CLASSES[$name], $panel + Payload::object(config('services.'.$name)))
            : Socialite::driver($name);

        if (! $driver instanceof AbstractProvider) {
            throw new RuntimeException("Provider [{$provider}] is not a Socialite OAuth2 provider.");
        }

        return $driver->setRequest($request);
    }
}
