<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\LoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Models\ActivityLog;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * @see packages/api/routes/api.php:126 (old /login)
 * @see src/frontend/client-area/src/shared/session/session.api.ts:223-233 and src/views/auth/LoginView.vue (the login steps)
 */
class LoginTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_email_only_step_asks_for_password(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:21 (`response.data.use_password === true`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com'])
            ->assertOk()
            ->assertJson(['use_password' => true]);
    }

    /**
     * Community has no sign-up, so its `LoginPasswordSetup` default asks nothing – a user whose
     * password the panel generated (the Hub-paired setup) gets the usual password step, and no code is mailed.
     */
    public function test_community_has_no_set_password_step(): void
    {
        $this->assertInstanceOf(\PanelAlpha\ClientArea\Support\NoLoginPasswordSetup::class, app(\PanelAlpha\ClientArea\Contracts\LoginPasswordSetup::class));
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'password123']);
        $user->forceFill(['password_generated' => true])->save();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:21 (`response.data.use_password === true`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com'])
            ->assertOk()
            ->assertExactJson(['use_password' => true]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the error list)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'Another!Passw0rd'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
        $this->assertGuest();
    }

    public function test_login_rejects_an_email_array_with_422(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // A malformed `email[]` must be a 422 (the old request rule was `required|string|email`),
        // never a cast the service could narrow.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => ['user@example.com']])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the SPA surfaces the error alert)
            ->assertJsonValidationErrors('email');
    }

    public function test_login_succeeds_and_returns_home_with_user(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
            'name' => 'Demo User',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/shared/session/session.store.ts:116-117 (`store.commit('setHome', response.data)`, `response.data.user.services`)
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', [
                'email' => 'user@example.com',
                'password' => 'password123',
                'remember' => true,
            ]);

        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540 (`store.commit('setHome', response.data)`, `response.data.user.services`)
        $response
            ->assertOk()
            ->assertJsonPath('user.email', 'user@example.com')
            ->assertJsonPath('user.name', 'Demo User')
            ->assertJsonStructure([
                'app' => ['theme', 'languages'],
                'user' => ['email', 'services', 'language'],
            ]);

        $this->assertAuthenticatedAs(User::query()->where('email', 'user@example.com')->first());
    }

    public function test_login_without_a_stateful_origin_answers_a_clean_error(): void
    {
        $this->configureEngine();
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // Without an Origin/Referer Sanctum never starts a session; the login
        // must answer the CA's 422 shape, never a 500 from session().
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the SPA surfaces the error alert)
        $this->postJson('/api/login', [
            'email' => 'user@example.com',
            'password' => 'password123',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_invalid_credentials_return_validation_error(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:225 (the CA surfaces the error alert)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', [
                'email' => 'user@example.com',
                'password' => 'wrong-password',
            ])
            ->assertStatus(422);
    }

    /**
     * A wrong password is an activity entry for the account with the address it
     * came from, never what was typed; an address with no account has no one to
     * file it under.
     */
    public function test_a_wrong_password_for_an_account_is_an_activity_entry_without_the_password(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        foreach (['user@example.com', 'nobody@example.com'] as $email) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
            $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
                ->postJson('/api/login', ['email' => $email, 'password' => 'wrong-Passw0rd'])
                ->assertStatus(422);
        }

        $entry = ActivityLog::query()->sole();
        $this->assertSame([LoginService::FAILED_ACTION, $user->id, '/api/login', 'POST'], [$entry->action, (int) $entry->user_id, $entry->request_uri, $entry->request_method]);
        $this->assertNotEmpty($entry->ip_address);
        $this->assertNull($entry->admin_as_user);
        $this->assertStringNotContainsString('wrong-Passw0rd', (string) json_encode($entry->getAttributes()));
    }

    public function test_login_is_case_insensitive_on_email(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', [
                'email' => 'User@Example.com',
                'password' => 'password123',
            ])
            ->assertOk()
            ->assertJsonPath('user.email', 'user@example.com');
    }

    public function test_five_password_attempts_are_allowed_and_the_sixth_is_refused(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // The CA's two steps: the e-mail step, then the password. The limiter is per
        // lower(email)|ip and counts the password submissions only – five are answered, the sixth is 429.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:21 (`response.data.use_password === true`)
            $this->postLogin(['email' => 'user@example.com'])
                ->assertOk()
                ->assertJson(['use_password' => true]);

            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the CA surfaces the error alert)
            $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd'.$attempt])
                ->assertStatus(422)
                ->assertJsonValidationErrors('email');
        }

        // The e-mail step is still answered; the password attempt is refused.
        $this->postLogin(['email' => 'user@example.com'])->assertOk();
        $refused = $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd6'])
            ->assertStatus(429);

        // The wait in whole seconds, within the one-minute window: the login card counts it down instead of a bare "Too Many Attempts".
        // CA reads: src/frontend/client-area/src/views/auth/login/login-errors.ts:55 (`response.headers['retry-after']`)
        $retryAfter = $refused->headers->get('Retry-After');
        $this->assertIsString($retryAfter);
        $this->assertMatchesRegularExpression('/^\d+$/', $retryAfter);
        $this->assertGreaterThan(0, (int) $retryAfter);
        $this->assertLessThanOrEqual(60, (int) $retryAfter);
    }

    public function test_the_email_step_has_its_own_looser_limit_per_ip(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // The step that only names the address is not an attempt: 20 a minute from one IP address.
        for ($step = 1; $step <= 20; $step++) {
            $this->postLogin(['email' => 'user@example.com'])->assertOk();
        }

        $this->postLogin(['email' => 'user@example.com'])->assertStatus(429);
    }

    public function test_each_email_address_has_its_own_five_attempts(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // Another address from the same IP address has its own five attempts.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd'.$attempt])
                ->assertStatus(422);
        }

        $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd6'])
            ->assertStatus(429);
        $this->postLogin(['email' => 'other@example.com', 'password' => 'Wrong!Passw0rd6'])
            ->assertStatus(422);
    }

    public function test_attempts_made_while_the_clock_ran_days_ahead_do_not_lock_the_login_once_it_is_corrected(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // A host without NTP, three days ahead: the limit holds there as usual.
        $this->travel(3)->days();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd'.$attempt])
                ->assertStatus(422);
        }
        $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd6'])
            ->assertStatus(429);

        // The clock is put right: the window counted on the other clock is gone, not days long.
        $this->travelBack();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd'.$attempt])
                ->assertStatus(422);
        }
        $refused = $this->postLogin(['email' => 'user@example.com', 'password' => 'Wrong!Passw0rd6'])
            ->assertStatus(429);
        $this->assertLessThanOrEqual(60, (int) $refused->headers->get('Retry-After'));

        $this->travel(61)->seconds();
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->postLogin(['email' => 'user@example.com', 'password' => 'password123'])->assertOk();
    }

    public function test_login_never_calls_the_engine(): void
    {
        // /login returns the /home payload; it must read the mirror/cache only.
        // The Engine is configured so a read of the Engine really fails instead
        // of being swallowed as EngineNotConfigured.
        $this->configureEngine();
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', [
                'email' => 'user@example.com',
                'password' => 'password123',
            ])
            ->assertOk();
    }

    public function test_authenticated_home_includes_user(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540
        $this->actingAs($user)
            ->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.email', 'user@example.com');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postLogin(array $payload): TestResponse
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        return $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', $payload);
    }
}
