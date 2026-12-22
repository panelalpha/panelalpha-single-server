<?php

namespace Tests\Feature\Auth;

use App\Models\Setting;
use App\Models\User;
use App\Services\Auth\SocialLoginService;
use App\Support\SocialProviders;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteTwoUser;
use Mockery;
use Illuminate\Database\UniqueConstraintViolationException;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\SocialIdentity;
use PanelAlpha\ClientArea\Contracts\SocialLoginCredentials;
use PanelAlpha\ClientArea\Contracts\SocialUserResolution;
use PanelAlpha\ClientArea\Contracts\SocialUserResolver;
use App\Services\Auth\SingleUserSocialResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Social login. Community is single-user, so the callback never registers a
 * user and never starts a trial – and a provider identity signs in only the
 * user whose stored `social_auth.<provider>_id` it matches (or, on a first
 * link, whose provider-verified email equals the panel user's).
 *
 * CA:
 *  - `GET /auth/{provider}/redirect-url` from the login page; reads
 *    `response.data.data.url` (packages/client-area/src/views/Login.vue:757,759).
 *  - `POST /auth/{provider}/callback` forwards the query string and treats the
 *    successful response as the /home payload (packages/client-area/src/apis/Auth.js:152,154);
 *    an `account_already_exists` body routes back to /login
 *    (packages/client-area/src/views/SocialLogin.vue:58).
 *  - `/home` drives the buttons through `app.integrations.auth`
 *    (packages/client-area/src/views/Login.vue:544).
 *
 * Old: packages/api/routes/api.php:96-97,
 * packages/api/app/Http/Controllers/AuthController.php:1129-1242,
 * packages/api/app/Lib/Integrations/Auth/AbstractAuth.php:50-85.
 */
class SocialLoginTest extends TestCase
{
    use RefreshDatabase;

    private function enableProvider(string $provider): void
    {
        $driver = SocialProviders::driver($provider);
        config()->set("services.{$driver}.client_id", 'client-id');
        config()->set("services.{$driver}.client_secret", 'client-secret');
    }

    /**
     * Mock the Socialite provider chain: the service always passes the SPA
     * callback URL to `redirectUrl()`, so a wrong callback fails the test, and
     * never makes the driver stateless.
     */
    private function fakeSocialite(string $provider, SocialiteUser $remote, string $target = 'https://provider.example/authorize', ?string $origin = null): void
    {
        $providerMock = Mockery::mock(AbstractProvider::class);
        $providerMock->shouldReceive('redirectUrl')
            ->with(($origin ?? config('app.url')).'/auth/'.$provider.'/callback')
            ->andReturnSelf();
        $providerMock->shouldNotReceive('stateless');
        $providerMock->shouldReceive('setRequest')->andReturnSelf();
        $providerMock->shouldReceive('user')->andReturn($remote);
        $redirect = Mockery::mock(RedirectResponse::class);
        $redirect->shouldReceive('getTargetUrl')->andReturn($target);
        $providerMock->shouldReceive('redirect')->andReturn($redirect);

        Socialite::shouldReceive('driver')->with(SocialProviders::driver($provider))->andReturn($providerMock);
    }

    /**
     * A real Socialite user object, so `vouchesForEmail()` can read the raw
     * verified-email flag the providers set (`Two/GoogleProvider.php:91`,
     * `Two/LinkedInOpenIdProvider.php:80`).
     *
     * @param  array<string, mixed>  $raw
     */
    private function remoteUser(string $id, string $email, array $raw = []): SocialiteUser
    {
        return (new SocialiteTwoUser())
            ->map([
                'id' => $id,
                'name' => 'Social User',
                'email' => $email,
                'nickname' => 'social',
                'avatar' => null,
            ])
            ->setRaw(array_merge(['id' => $id, 'email' => $email], $raw));
    }

    /** The old `account_already_exists` 422 the CA keys on (SocialLogin.vue:58). */
    private function assertAccountExists(\Illuminate\Testing\TestResponse $response): void
    {
        $response->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/login/social-callback-redirect.ts:60 (`error_type === "account_already_exists"`)
            ->assertJsonPath('error_type', 'account_already_exists')
            ->assertJsonPath('errors.0.0', 'Account Already Exists');
    }

    /** The Client Area's own XHR: its Origin makes the request stateful (Sanctum), so it has the browser's session. */
    private function fromClientArea(): static
    {
        return $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    /**
     * Google as Socialite builds it from config, with its token and user calls answered here; `$calls` counts them.
     *
     * @param  array<string, mixed>  $user
     */
    private function fakeGoogleRoundTrip(array $user, int &$calls): void
    {
        $handler = function () use ($user, &$calls) {
            $calls++;

            return \GuzzleHttp\Promise\Create::promiseFor($calls % 2 === 1
                ? new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['access_token' => 'token', 'expires_in' => 3600]))
                : new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode($user)));
        };
        $driver = Socialite::driver('google');
        $this->assertInstanceOf(AbstractProvider::class, $driver);
        $driver->setHttpClient(new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($handler)]));
    }

    public function test_redirect_url_keeps_a_state_for_the_callback_in_the_browsers_session(): void
    {
        $this->enableProvider('google');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $url = (string) $this->fromClientArea()->getJson('/api/auth/google/redirect-url')->assertOk()->json('data.url');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertIsString($query['state'] ?? null);
        $this->assertSame(40, strlen($query['state']));
        $this->assertSame($query['state'], session('state'));
    }

    public function test_a_sign_in_this_browser_started_signs_in_once(): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $calls = 0;
        $this->fakeGoogleRoundTrip(['sub' => '1', 'email' => 'panel@example.com', 'email_verified' => true, 'name' => 'Panel'], $calls);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $url = (string) $this->fromClientArea()->getJson('/api/auth/google/redirect-url')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $state = (string) $query['state'];

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373 (the query string the provider sent back)
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state='.urlencode($state))
            ->assertOk()->assertJsonPath('user.email', 'panel@example.com');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(2, $calls);
        $this->assertNull(session('state'));

        // The state is used up: the same callback again is someone replaying it. (A fresh driver, as every PHP-FPM
        // request builds: Socialite keeps the user it read on a driver.)
        auth()->guard('web')->logout();
        Socialite::forgetDrivers();
        $this->fakeGoogleRoundTrip(['sub' => '1', 'email' => 'panel@example.com', 'email_verified' => true], $calls);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state='.urlencode($state))
            ->assertStatus(422)->assertJsonPath('error_type', 'invalid_state');
        $this->assertSame(2, $calls);
    }

    /**
     * Login CSRF and a stolen code: a callback with a `state` this browser was not given, or with none, never reaches
     * the provider and signs no one in.
     */
    public function test_a_callback_this_browser_did_not_start_is_refused_before_the_provider_is_asked(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $calls = 0;
        $this->fakeGoogleRoundTrip(['sub' => '1', 'email' => 'panel@example.com', 'email_verified' => true], $calls);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318 (this browser started a sign-in of its own)
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url')->assertOk();

        foreach (['?code=c0de&state=someone-elses', '?code=c0de', '?code=c0de&state='.urlencode('{"reseller_domain":"elsewhere.example.net"}')] as $query) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
            // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
            // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (numeric keys show the message alone)
            $this->fromClientArea()->postJson('/api/auth/google/callback'.$query)
                ->assertStatus(422)
                ->assertJsonPath('error_type', 'invalid_state')
                ->assertJsonPath('errors.0.0', 'This sign-in was not started in this browser. Start it again from the login page.');
        }

        // A browser that started nothing at all.
        $this->flushSession();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state=x')
            ->assertStatus(422)->assertJsonPath('error_type', 'invalid_state');

        $this->assertSame(0, $calls);
        $this->assertGuest();
    }

    public function test_each_tab_finishes_the_sign_in_it_started(): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $calls = 0;
        $answer = ['sub' => '1', 'email' => 'panel@example.com', 'email_verified' => true, 'name' => 'Panel'];
        $this->fakeGoogleRoundTrip($answer, $calls);
        $first = $this->startGoogleSignIn();
        $second = $this->startGoogleSignIn();
        $this->assertNotSame($first, $second);

        // A callback this browser did not start uses up neither.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state=someone-elses')
            ->assertStatus(422)->assertJsonPath('error_type', 'invalid_state');

        // A fresh driver for each callback, as every PHP-FPM request builds: Socialite keeps the user it read on a driver.
        foreach ([$first, $second] as $state) {
            Socialite::forgetDrivers();
            $this->fakeGoogleRoundTrip($answer, $calls);
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
            $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state='.urlencode($state))
                ->assertOk()->assertJsonPath('user.email', 'panel@example.com');
            $this->assertAuthenticatedAs($user);
        }
        $this->assertSame(4, $calls);

        auth()->guard('web')->logout();
        foreach ([$first, $second] as $state) {
            Socialite::forgetDrivers();
            $this->fakeGoogleRoundTrip($answer, $calls);
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
            // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
            $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state='.urlencode($state))
                ->assertStatus(422)->assertJsonPath('error_type', 'invalid_state');
        }
    }

    public function test_a_sign_up_keeps_its_plan_when_another_tab_opens_the_login_page(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $log = [];
        $plans = [];
        $this->fakeResolver([SocialUserResolution::register()], $user, $log, null, self::planFromQuery(), $plans);
        $this->enableProvider('google');
        $calls = 0;
        $this->fakeGoogleRoundTrip(['sub' => '1', 'email' => 'new@example.com', 'email_verified' => true], $calls);
        $signUp = $this->startGoogleSignIn('?plan_id=7');
        $this->startGoogleSignIn();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state='.urlencode($signUp))->assertOk();

        $this->assertSame([7], $plans);
    }

    /** The `state` of a sign-in the browser starts. */
    private function startGoogleSignIn(string $query = ''): string
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $url = (string) $this->fromClientArea()->getJson('/api/auth/google/redirect-url'.$query)->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $provider);

        return is_string($provider['state'] ?? null) ? $provider['state'] : '';
    }

    public function test_redirect_url_returns_the_socialite_url(): void
    {
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'a@example.com'), 'https://accounts.google.com/o/oauth2/auth?x=1');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/google/redirect-url');

        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response->assertOk()->assertJsonPath('data.url', 'https://accounts.google.com/o/oauth2/auth?x=1');
    }

    public function test_redirect_url_uses_the_stored_panel_url_for_the_callback(): void
    {
        Setting::set('userapp.url', 'https://new.example.com:8443');
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'a@example.com'), 'https://accounts.google.com/o/oauth2/auth?x=1', 'https://new.example.com:8443');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/google/redirect-url');

        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response->assertOk()->assertJsonPath('data.url', 'https://accounts.google.com/o/oauth2/auth?x=1');
    }

    public function test_redirect_url_builds_the_real_provider_from_config(): void
    {
        $this->enableProvider('google');

        // No Socialite mock here: the driver is built from config/services.php,
        // which must carry the `redirect` key Socialite requires
        // (vendor/laravel/socialite/src/SocialiteManager.php:242).
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/google/redirect-url');

        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response->assertOk();
        $url = $response->json('data.url');
        $this->assertIsString($url);
        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        $this->assertStringContainsString('redirect_uri=', $url);
    }

    /** A call without the browser's session is refused, and nothing is logged as an error. */
    public function test_redirect_url_without_a_session_is_a_422_not_an_error(): void
    {
        $this->enableProvider('google');
        Log::spy();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:324 (here without the browser's cookies)
        $this->getJson('/api/auth/google/redirect-url')
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:502 (`getErrorMessage(error)`)
            ->assertJsonPath('message', 'Start the sign-in from the login page in your browser.');

        Log::shouldNotHaveReceived('error');
    }

    public function test_redirect_url_is_404_for_an_unconfigured_provider(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url')->assertNotFound();
    }

    public function test_callback_signs_in_the_stored_provider_id_only(): void
    {
        // The provider email differs from the panel user's: the stored id, not
        // the email, is what signs the user in.
        $user = User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => '987', 'github_user' => ['id' => '987']],
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'social@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback');

        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $response->assertOk()->assertJsonPath('user.email', 'panel@example.com');
        $this->assertAuthenticatedAs($user);
    }

    public function test_callback_refuses_a_foreign_provider_id(): void
    {
        User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => 'stored-1', 'github_user' => ['id' => 'stored-1']],
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('other-2', 'panel@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
    }

    public function test_callback_refuses_an_empty_provider_id(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        // The provider answers without an id: there is nothing to match or
        // store.
        $this->fakeSocialite('google', $this->remoteUser('', 'panel@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
    }

    public function test_callback_refuses_an_unlinked_identity_with_a_different_email(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'other@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
        $this->assertSame(1, User::query()->count());
    }

    public function test_callback_refuses_an_unverified_email(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => false]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
    }

    public function test_callback_refuses_a_provider_without_a_verified_email_signal(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('facebook');
        // Facebook's raw `verified` flags the account, not the address, so the
        // first link must be refused even with an equal email.
        $this->fakeSocialite('facebook', $this->remoteUser('1', 'panel@example.com', ['verified' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/facebook/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
    }

    public function test_callback_links_a_verified_equal_email_and_stores_the_id(): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('linkedin');
        // Case-insensitive comparison plus the provider's vouch: the CA's
        // `linkedin` slug uses Socialite's OpenID driver, whose raw payload
        // carries the `email_verified` signal
        // (vendor/laravel/socialite/src/Two/LinkedInOpenIdProvider.php:80).
        $this->fakeSocialite('linkedin', $this->remoteUser('77', 'PANEL@example.com', ['email_verified' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/linkedin/callback');

        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $response->assertOk()->assertJsonPath('user.email', 'panel@example.com');
        $this->assertAuthenticatedAs($user);

        $user->refresh();
        $this->assertSame('77', $user->social_auth['linkedin_id'] ?? null);
    }

    public function test_redirect_url_builds_the_real_linkedin_openid_provider_from_config(): void
    {
        $this->enableProvider('linkedin');

        // No Socialite mock here: the driver is built from services.linkedin-openid
        // and must be the OpenID driver (linkedin.com/oauth/v2/authorization),
        // not the legacy one.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/linkedin/redirect-url');

        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response->assertOk();
        $url = $response->json('data.url');
        $this->assertIsString($url);
        $this->assertStringStartsWith('https://www.linkedin.com/oauth/v2/authorization', $url);

        // The OpenID driver asks for the OIDC scopes and returns to the CA's
        // callback, not the API (Laravel Socialite's default OAuth2 scopes would
        // be r_liteprofile/r_emailaddress and a wrong redirect would strand the
        // browser).
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('openid profile email', $query['scope'] ?? null);
        $this->assertSame('http://localhost/auth/linkedin/callback', $query['redirect_uri'] ?? null);
    }

    /**
     * A LinkedIn first link needs the OpenID driver's verified-email signal:
     * a missing flag, an explicit `false` and a truthy string are all refused.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function linkedinEmailVouches(): array
    {
        return [
            'no flag' => [[]],
            'false' => [['email_verified' => false]],
            'string true' => [['email_verified' => 'true']],
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    #[DataProvider('linkedinEmailVouches')]
    public function test_callback_refuses_a_linkedin_email_without_a_verified_flag(array $raw): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('linkedin');
        $this->fakeSocialite('linkedin', $this->remoteUser('77', 'panel@example.com', $raw));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/linkedin/callback');

        $this->assertAccountExists($response);
        $this->assertGuest();
        $user->refresh();
        $this->assertNull($user->social_auth['linkedin_id'] ?? null);
    }

    public function test_callback_keeps_other_providers_social_auth_keys(): void
    {
        $user = User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['google_id' => 'g-1', 'google_user' => ['id' => 'g-1']],
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'panel@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback')
            ->assertOk();

        $user->refresh();
        $this->assertSame('g-1', $user->social_auth['google_id'] ?? null);
        $this->assertSame('987', $user->social_auth['github_id'] ?? null);
    }

    public function test_callback_refuses_a_two_factor_user_with_the_password_hint(): void
    {
        User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => '987', 'github_user' => ['id' => '987']],
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'panel@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback');

        // The unchanged CA cannot finish a 2FA challenge
        // after a provider login, so a 2FA user is refused with the old-style
        // 422 with an `error_type`; the old `{two_factor:true}` answer must be gone.
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (numeric keys show the message alone)
        $response->assertStatus(422)
            ->assertJsonPath('error_type', 'two_factor_enabled')
            ->assertJsonPath('errors.0.0', 'Two-factor authentication is enabled – sign in with your password.')
            ->assertJsonMissingPath('two_factor');
    }

    public function test_callback_starts_no_session_for_a_two_factor_user(): void
    {
        User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => '987', 'github_user' => ['id' => '987']],
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'panel@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback')
            ->assertStatus(422);

        // No session and no `login.id` stash (the removed challenge branch).
        $this->assertGuest();
        $this->assertNull(session('login.id'));
    }

    public function test_callback_does_not_link_a_two_factor_user(): void
    {
        $user = User::factory()->create([
            'email' => 'panel@example.com',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback')
            ->assertStatus(422);

        // A refused 2FA login changes no `social_auth`
        // key, not even the first-link `<provider>_id`.
        $user->refresh();
        $this->assertNull($user->social_auth['google_id'] ?? null);
        $this->assertNull($user->social_auth['google_user'] ?? null);
    }

    public function test_callback_regenerates_the_session_on_a_successful_login(): void
    {
        User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => '987', 'github_user' => ['id' => '987']],
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'panel@example.com'));

        // The web SessionGuard rotates the id inside login() as well, so a
        // mocked guard isolates the service's own regenerate().
        $guard = Mockery::mock(StatefulGuard::class);
        $guard->shouldReceive('login')->once();
        $this->app->instance(StatefulGuard::class, $guard);

        $session = app('session')->driver();
        $session->setId(str_repeat('a', 40));
        $session->start();
        $before = $session->getId();

        $request = Request::create('/api/auth/github/callback', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        $this->app->instance(Request::class, $request);

        app(SocialLoginService::class)->callback('github', $request);

        $this->assertNotSame($before, $session->getId());
    }

    public function test_callback_persists_a_first_link_only_after_the_session_check(): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => true]));

        // The login/session step fails: the first link must not have been
        // persisted before it.
        $guard = Mockery::mock(StatefulGuard::class);
        $guard->shouldReceive('login')->once()->andThrow(new RuntimeException('session store down'));
        $this->app->instance(StatefulGuard::class, $guard);

        $session = app('session')->driver();
        $session->start();
        $request = Request::create('/api/auth/google/callback', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        $this->app->instance(Request::class, $request);

        try {
            app(SocialLoginService::class)->callback('google', $request);
            $this->fail('Expected the login failure to bubble.');
        } catch (RuntimeException) {
            // expected
        }

        $user->refresh();
        $this->assertNull($user->social_auth['google_id'] ?? null);
        $this->assertNull($user->social_auth['google_user'] ?? null);
    }

    public function test_callback_logs_the_old_activity_action(): void
    {
        // The old panel's LogRequests wrote the route name as the activity
        // action; the CA translates `user.social_auth_handle_callback`
        // (packages/api/routes/api.php:97).
        User::factory()->create([
            'email' => 'panel@example.com',
            'social_auth' => ['github_id' => '987', 'github_user' => ['id' => '987']],
        ]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('987', 'panel@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback')
            ->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.social_auth_handle_callback']);
    }

    public function test_callback_never_registers_a_second_user(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $this->enableProvider('facebook');
        $this->fakeSocialite('facebook', $this->remoteUser('5', 'other@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/facebook/callback');

        $this->assertAccountExists($response);
        $this->assertSame(1, User::query()->count());
    }

    public function test_callback_is_404_when_no_panel_user_exists(): void
    {
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('1', 'a@example.com'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback')
            ->assertNotFound();
    }

    public function test_home_lists_only_configured_providers(): void
    {
        $this->enableProvider('linkedin');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');

        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:416
        $response->assertOk()->assertJsonPath('app.integrations.auth', ['linkedin']);
    }

    /**
     * A paid edition keeps the credentials in the panel (the Admin Area's auth
     * integrations, `SocialLoginCredentials`): they are preferred over the
     * environment and build the driver without changing the config.
     */
    public function test_credentials_kept_by_the_panel_are_preferred_over_the_environment(): void
    {
        config()->set('services.github.client_id', 'env-id');
        config()->set('services.github.client_secret', 'env-secret');
        $this->app->instance(SocialLoginCredentials::class, new class implements SocialLoginCredentials
        {
            public function for(string $provider): ?array
            {
                return $provider === 'google' ? ['client_id' => 'panel-id', 'client_secret' => 'panel-secret'] : null;
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:416
        $response->assertOk()->assertJsonPath('app.integrations.auth', ['google', 'github']);

        // No Socialite mock: the real driver is built from the panel's client.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/google/redirect-url');
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response->assertOk();
        $this->assertStringContainsString('client_id=panel-id', (string) $response->json('data.url'));
        $this->assertNull(config('services.google.client_id'));
        $this->assertSame(['client_id' => 'env-id', 'client_secret' => 'env-secret'], SocialProviders::credentials('github'));
    }

    public function test_community_keeps_no_social_credentials_of_its_own(): void
    {
        $this->assertNull(app(SocialLoginCredentials::class)->for('google'));
        $this->assertNull(SocialProviders::credentials('google'));
    }

    public function test_callback_is_404_for_an_unconfigured_provider(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->postJson('/api/auth/google/callback')->assertNotFound();
    }

    public function test_callback_maps_a_provider_failure_to_a_validation_error(): void
    {
        $this->enableProvider('google');

        $providerMock = Mockery::mock(AbstractProvider::class);
        $providerMock->shouldReceive('redirectUrl')->andReturnSelf();
        $providerMock->shouldReceive('setRequest')->andReturnSelf();
        $providerMock->shouldReceive('user')->andThrow(new RuntimeException('denied'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($providerMock);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (numeric error keys show the message alone)
        $response->assertStatus(422)
            ->assertJsonPath('errors.0.0', 'Something went wrong. Please try again later.');
    }

    /**
     * A resolver that answers from a script and records what the host calls, so
     * the order of the host's steps can be asserted.
     *
     * @param  list<SocialUserResolution>  $finds  one answer per `find()` call
     * @param  list<string>  $log  filled with the calls in order
     * @param  (\Closure(Request): ?int)|null  $signUpPlan  the answer of `signUpPlan()` (it may throw); null answers null
     * @param  list<int|null>  $registerPlans  filled with the `$planId` each `register()` call got
     */
    private function fakeResolver(array $finds, ?User $registered, array &$log, ?\Closure $onSignedIn = null, ?\Closure $signUpPlan = null, array &$registerPlans = []): void
    {
        $this->app->instance(SocialUserResolver::class, new class($finds, $registered, $log, $onSignedIn, $signUpPlan, $registerPlans) implements SocialUserResolver
        {
            /**
             * @param  list<SocialUserResolution>  $finds
             * @param  list<string>  $log
             * @param  (\Closure(Request): ?int)|null  $signUpPlan
             * @param  list<int|null>  $registerPlans
             */
            public function __construct(private array $finds, private readonly ?User $registered, private array &$log, private readonly ?\Closure $onSignedIn, private readonly ?\Closure $signUpPlan, private array &$registerPlans) {}

            public function signUpPlan(Request $request): ?int
            {
                $this->log[] = 'signUpPlan';

                return $this->signUpPlan === null ? null : ($this->signUpPlan)($request);
            }

            public function find(SocialIdentity $identity): SocialUserResolution
            {
                $this->log[] = 'find';

                return array_shift($this->finds) ?? throw new RuntimeException('find() called too often');
            }

            public function register(Request $request, SocialIdentity $identity, ?int $planId = null): PanelUser
            {
                $this->log[] = 'register';
                $this->registerPlans[] = $planId;

                return $this->registered ?? throw new UniqueConstraintViolationException('sqlite', 'insert into users', [], new RuntimeException('duplicate'));
            }

            public function signedIn(PanelUser $user, SocialIdentity $identity): void
            {
                $this->log[] = 'signedIn';

                if ($this->onSignedIn !== null) {
                    ($this->onSignedIn)($user);
                }
            }
        });
    }

    /** The double's `signUpPlan()`: the `plan_id` query value as an int, or null (what a register page sends or a login page leaves out). */
    private static function planFromQuery(): \Closure
    {
        return static fn (Request $request): ?int => $request->query('plan_id') === null ? null : (int) $request->query('plan_id');
    }

    public function test_the_plan_the_resolver_returns_at_redirect_url_reaches_register_at_the_callback_once(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $log = [];
        $plans = [];
        $this->fakeResolver([SocialUserResolution::register()], $user, $log, null, self::planFromQuery(), $plans);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('g-9', 'new@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318 (the register page sends `plan_id`)
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=7')->assertOk();
        $this->assertSame(7, session('social_sign_up_plan_id'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->fromClientArea()->postJson('/api/auth/google/callback')->assertOk();

        $this->assertSame(['signUpPlan', 'find', 'register', 'signedIn'], $log);
        $this->assertSame([7], $plans);
        $this->assertFalse(session()->has('social_sign_up_plan_id'));
    }

    public function test_a_redirect_without_a_plan_removes_the_plan_of_an_earlier_click(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $log = [];
        $plans = [];
        $this->fakeResolver([SocialUserResolution::register()], $user, $log, null, self::planFromQuery(), $plans);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('g-9', 'new@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318 (the register page, then the login page)
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=7')->assertOk();
        $this->assertSame(7, session('social_sign_up_plan_id'));
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url')->assertOk();
        $this->assertFalse(session()->has('social_sign_up_plan_id'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->fromClientArea()->postJson('/api/auth/google/callback')->assertOk();

        $this->assertSame([null], $plans);
    }

    public function test_a_plan_the_resolver_refuses_is_a_422_on_plan_id_and_no_provider_url(): void
    {
        $log = [];
        $this->fakeResolver([], null, $log, null, static function (): never {
            throw ValidationException::withMessages(['plan_id' => 'Invalid value']);
        });
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'a@example.com'), 'https://accounts.google.com/o/oauth2/auth?x=1');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $response = $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=99');

        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:40 (the `errors` bag messages, not the generic key 0 error)
        $response->assertStatus(422)
            ->assertJsonPath('errors.plan_id.0', 'Invalid value')
            ->assertJsonMissingPath('errors.0')
            ->assertJsonMissingPath('data.url');
        $this->assertSame(['signUpPlan'], $log);
        $this->assertFalse(session()->has('social_sign_up_plan_id'));
    }

    public function test_an_unknown_provider_with_a_plan_is_404_and_the_resolver_is_not_asked(): void
    {
        $log = [];
        $this->fakeResolver([], null, $log, null, self::planFromQuery());
        $this->enableProvider('google');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/unknown/redirect-url?plan_id=7')->assertNotFound();

        $this->assertSame([], $log);
        $this->assertFalse(session()->has('social_sign_up_plan_id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function callbackOutcomes(): array
    {
        return [
            'found' => ['found'],
            'account exists' => ['account_exists'],
            'two factor refusal' => ['two_factor'],
        ];
    }

    #[DataProvider('callbackOutcomes')]
    public function test_every_callback_outcome_clears_the_kept_plan(string $outcome): void
    {
        $attributes = ['email' => 'panel@example.com'];
        if ($outcome === 'two_factor') {
            $attributes += [
                'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
                'two_factor_confirmed_at' => now(),
            ];
        }
        $user = User::factory()->create($attributes);
        $log = [];
        $plans = [];
        $resolution = $outcome === 'account_exists' ? SocialUserResolution::accountExists() : SocialUserResolution::found($user);
        $this->fakeResolver([$resolution], null, $log, null, self::planFromQuery(), $plans);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=7')->assertOk();
        $this->assertSame(7, session('social_sign_up_plan_id'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->fromClientArea()->postJson('/api/auth/google/callback');

        $this->assertFalse(session()->has('social_sign_up_plan_id'));
        $this->assertSame([], $plans);
    }

    public function test_a_callback_with_a_wrong_state_clears_the_kept_plan(): void
    {
        User::factory()->create(['email' => 'panel@example.com']);
        $log = [];
        $this->fakeResolver([], null, $log, null, self::planFromQuery());
        $this->enableProvider('google');
        $calls = 0;
        $this->fakeGoogleRoundTrip(['sub' => '1', 'email' => 'panel@example.com', 'email_verified' => true], $calls);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=7')->assertOk();
        $this->assertSame(7, session('social_sign_up_plan_id'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any other `error_type` goes back to the login page)
        $this->fromClientArea()->postJson('/api/auth/google/callback?code=c0de&state=someone-elses')
            ->assertStatus(422)->assertJsonPath('error_type', 'invalid_state');

        $this->assertFalse(session()->has('social_sign_up_plan_id'));
        $this->assertSame(['signUpPlan'], $log);
    }

    public function test_community_keeps_no_sign_up_plan(): void
    {
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'a@example.com'), 'https://accounts.google.com/o/oauth2/auth?x=1');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:318
        $this->fromClientArea()->getJson('/api/auth/google/redirect-url?plan_id=5')
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:318
            ->assertOk()->assertJsonPath('data.url', 'https://accounts.google.com/o/oauth2/auth?x=1');

        $this->assertInstanceOf(SingleUserSocialResolver::class, app(SocialUserResolver::class));
        $this->assertFalse(session()->has('social_sign_up_plan_id'));
    }

    public function test_the_default_resolver_is_the_single_user_one(): void
    {
        $this->assertInstanceOf(SingleUserSocialResolver::class, app(SocialUserResolver::class));
    }

    public function test_a_register_answer_creates_the_user_signs_in_and_writes_the_link(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $log = [];
        $this->fakeResolver([SocialUserResolution::register()], $user, $log);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('g-9', 'new@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $response->assertOk()->assertJsonPath('user.email', 'new@example.com');
        $this->assertSame(['find', 'register', 'signedIn'], $log);
        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('g-9', $user->social_auth['google_id'] ?? null);
        $this->assertSame('g-9', $user->social_auth['google_user']['id'] ?? null);
    }

    public function test_a_found_two_factor_user_calls_neither_signed_in_nor_writes(): void
    {
        $user = User::factory()->create([
            'email' => 'panel@example.com',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        $log = [];
        $this->fakeResolver([SocialUserResolution::found($user)], null, $log);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback')
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (`error_type`)
            ->assertJsonPath('error_type', 'two_factor_enabled');

        $this->assertSame(['find'], $log);
        $this->assertGuest();
        $user->refresh();
        $this->assertNull($user->social_auth['google_id'] ?? null);
    }

    public function test_a_closed_registration_answers_its_error_type(): void
    {
        $log = [];
        $this->fakeResolver([SocialUserResolution::registrationClosed()], null, $log);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'new@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (numeric keys show the message alone)
        $response->assertStatus(422)
            ->assertJsonPath('error_type', 'registration_closed')
            ->assertJsonPath('errors.0.0', 'Sign-up is closed. Ask the administrator for an account.');
        $this->assertSame(['find'], $log);
        $this->assertGuest();
    }

    public function test_a_missing_email_answers_its_error_type(): void
    {
        $log = [];
        $this->fakeResolver([SocialUserResolution::noEmail()], null, $log);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('1', ''));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback');

        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (numeric keys show the message alone)
        $response->assertStatus(422)
            ->assertJsonPath('error_type', 'no_email')
            ->assertJsonPath('errors.0.0', 'Your account with this provider gives no confirmed e-mail address.');
        $this->assertGuest();
    }

    public function test_signed_in_runs_after_login_and_before_the_link_write(): void
    {
        $user = User::factory()->create(['email' => 'panel@example.com']);
        $log = [];
        $seen = [];
        $this->fakeResolver([SocialUserResolution::found($user)], null, $log, function (User $u) use (&$seen): void {
            $seen = [
                'authenticated' => auth()->check(),
                'linked' => User::query()->find($u->id)?->social_auth['google_id'] ?? null,
            ];
        });
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('1', 'panel@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback')
            ->assertOk();

        $this->assertSame(['find', 'signedIn'], $log);
        $this->assertSame(['authenticated' => true, 'linked' => null], $seen);
        $this->assertSame('1', $user->refresh()->social_auth['google_id'] ?? null);
    }

    public function test_a_unique_violation_on_register_looks_again_and_signs_in_the_winner(): void
    {
        $user = User::factory()->create(['email' => 'new@example.com']);
        $log = [];
        $this->fakeResolver([SocialUserResolution::register(), SocialUserResolution::found($user)], null, $log);
        $this->enableProvider('google');
        $this->fakeSocialite('google', $this->remoteUser('g-3', 'new@example.com', ['verified_email' => true]));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/google/callback');

        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $response->assertOk()->assertJsonPath('user.email', 'new@example.com');
        $this->assertSame(['find', 'register', 'find', 'signedIn'], $log);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('g-3', $user->refresh()->social_auth['google_id'] ?? null);
    }

    public function test_the_callback_is_limited_to_five_requests_a_minute_per_ip(): void
    {
        RateLimiter::clear(TestNetwork::LOOPBACK);
        User::factory()->create(['email' => 'panel@example.com', 'social_auth' => ['github_id' => 'stored']]);
        $this->enableProvider('github');
        $this->fakeSocialite('github', $this->remoteUser('other', 'panel@example.com'));

        for ($i = 0; $i < 5; $i++) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
            $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
                ->postJson('/api/auth/github/callback')
                ->assertStatus(422);
        }

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:373
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/auth/github/callback')
            ->assertStatus(429);
    }
}
