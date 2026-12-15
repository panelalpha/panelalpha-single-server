<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\LoginService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The two-factor routes: /two-factor-challenge, enable/confirm/disable,
 * QR code, secret key, recovery codes.
 * @see packages/api/routes/api.php:788-829 (old two-factor routes)
 */
class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Sanctum starts the session (needed by the 2FA actions) only for a
        // trusted Origin, exactly as the Client Area sends.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
        // The 2FA routes need a recent password confirmation
        // (PasswordConfirmationTest); here the session already has one.
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_enable_exposes_qr_and_secret_key(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();

        $this->assertNotNull($user->fresh()->two_factor_secret);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:22
        // CA reads: src/frontend/client-area/src/views/account/profile/account.api.ts:22 (`response.data.svg`)
        $this->actingAs($user)
            ->getJson('/api/user/two-factor-qr-code')
            ->assertOk()
            ->assertJsonStructure(['svg', 'url']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:27
        // CA reads: src/frontend/client-area/src/views/account/profile/account.api.ts:27 (`response.data.secretKey`)
        $this->actingAs($user)
            ->getJson('/api/user/two-factor-secret-key')
            ->assertOk()
            ->assertJsonStructure(['secretKey']);
    }

    public function test_confirm_then_recovery_codes_then_disable(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();

        $secret = decrypt($user->fresh()->two_factor_secret);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)
            ->postJson('/api/user/confirmed-two-factor-authentication', ['code' => $code])
            ->assertOk();
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:237
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:237
        $this->actingAs($user)
            ->getJson('/api/user/two-factor-recovery-codes')
            ->assertOk()
            ->assertJsonCount(8);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:61
        $this->actingAs($user)->deleteJson('/api/user/two-factor-authentication')->assertOk();
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_login_with_two_factor_enabled_returns_challenge_and_challenge_completes(): void
    {
        $user = $this->userWithConfirmedTwoFactor();
        $secret = decrypt($user->two_factor_secret);

        // Password step now asks for a code instead of logging in.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`response.data.two_factor === true`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['two_factor' => true]);

        $this->assertGuest();

        // Complete the challenge with a valid TOTP code.
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['code' => $code])
            ->assertNoContent();

        $this->assertAuthenticatedAs($user->fresh());

        // The old panel recorded the login on the Device listener for both
        // password and 2FA logins.
        $device = \App\Models\Device::query()
            ->where('authenticatable_type', \App\Models\User::class)
            ->where('authenticatable_id', $user->id)
            ->first();
        $this->assertNotNull($device, 'The 2FA challenge did not record the device login.');
        $this->assertNotNull($device->last_login);
    }

    public function test_invalid_two_factor_code_is_rejected(): void
    {
        $this->userWithConfirmedTwoFactor();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`response.data.two_factor === true`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['two_factor' => true]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the CA surfaces the error through its interceptor)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonPath('errors.code.0', 'The entered code is invalid.');
    }

    /**
     * The secret is sealed with the application key. Once that key changed
     * (lost or made again, a database put back without it) the challenge says
     * that the secret cannot be read and how to get back in.
     */
    public function test_a_secret_sealed_with_another_application_key_is_a_422_that_says_so_not_a_500(): void
    {
        $user = $this->userWithConfirmedTwoFactor();
        $secret = decrypt($user->two_factor_secret);
        $otherKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $user->forceFill(['two_factor_secret' => $otherKey->encrypt($secret)])->save();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);

        $this->assertSame([422, 'two_factor_secret_unreadable'], [$response->status(), $response->json('code')]);
        $this->assertStringContainsString('application key changed', (string) $response->json('errors.code.0'));
        $this->assertStringContainsString('turn two-factor authentication off', (string) $response->json('message'));
        $this->assertGuest();
    }

    public function test_a_wrong_code_to_confirm_two_factor_answers_the_documented_message(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();

        // The dialog already shows the same words (`notification.account.2fa.error`).
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)
            ->postJson('/api/user/confirmed-two-factor-authentication', ['code' => '000000'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the dialog's failure copy)
            ->assertJsonValidationErrors('code')
            ->assertJsonPath('errors.code.0', 'The entered code is invalid.');
    }

    public function test_a_code_that_is_not_a_string_to_confirm_two_factor_is_refused_as_the_challenge_does(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();

        foreach ([[1, 2], ['code' => '123456']] as $code) {
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
            $this->actingAs($user)
                ->postJson('/api/user/confirmed-two-factor-authentication', ['code' => $code])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the dialog's failure copy)
                ->assertJsonPath('errors.code.0', 'The code field must be a string.');
        }
        $this->assertNull($user->fresh()->two_factor_confirmed_at);
    }

    public function test_a_challenge_without_a_session_is_refused_instead_of_failing(): void
    {
        $this->userWithConfirmedTwoFactor();

        // No Origin/Referer (a script, not the SPA): Sanctum starts no session,
        // which the throttle limiter and Fortify's request both need.
        $this->flushHeaders();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $response = $this->postJson('/api/two-factor-challenge', ['code' => '000000']);
        $response->assertStatus(422);
        // The Client Area reads errors.code for a code of up to 6 characters.
        $this->assertSame([LoginService::SESSION_EXPIRED_MESSAGE], $response->json('errors.code'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $response = $this->postJson('/api/two-factor-challenge', ['recovery_code' => 'not-a-real-recovery-code']);
        $response->assertStatus(422);
        $this->assertSame([LoginService::SESSION_EXPIRED_MESSAGE], $response->json('errors.recovery_code'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $response = $this->postJson('/api/two-factor-challenge');
        $response->assertStatus(422);
        $this->assertSame([LoginService::SESSION_EXPIRED_MESSAGE], $response->json('errors.code'));
    }

    public function test_two_factor_challenge_is_rate_limited(): void
    {
        $this->userWithConfirmedTwoFactor();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk();

        // throttle:two-factor: five per account and address, the sixth 429.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
            $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
                ->postJson('/api/two-factor-challenge', ['code' => '000000']);
        }

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['code' => '000000'])
            ->assertStatus(429);
    }

    public function test_two_factor_challenge_accepts_a_recovery_code_and_reports_an_invalid_one(): void
    {
        $user = $this->userWithConfirmedTwoFactor();
        $recoveryCode = $user->recoveryCodes()[0];

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`response.data.two_factor === true`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['two_factor' => true]);

        // A wrong recovery code answers on `recovery_code`, the key the CA reads
        // once the entered code is longer than six characters.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233 (`twoFactorAuthData = { recovery_code: … }`)
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`error.response.data.errors.recovery_code`)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['recovery_code' => 'not-a-real-recovery-code'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('recovery_code')
            ->assertJsonPath('errors.recovery_code.0', 'The entered backup code is invalid.');

        // A real recovery code completes the challenge (and is consumed).
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['recovery_code' => $recoveryCode])
            ->assertNoContent();

        $this->assertAuthenticatedAs($user->fresh());
    }

    /**
     * A user with 2FA already enabled and confirmed (hasEnabledTwoFactorAuthentication
     * requires both the secret and two_factor_confirmed_at).
     */
    private function userWithConfirmedTwoFactor(): User
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        // Recovery codes must be present for a challenge to be offered.
        app(\Laravel\Fortify\Actions\GenerateNewRecoveryCodes::class)($user);

        return $user->fresh();
    }
}
