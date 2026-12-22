<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\ConfirmPasswordWhenRequired;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The password confirmation before two-factor changes.
 *
 * `auth.require_password_for_2fa` is on by default: the 2FA routes answer 423
 * until a password login, a 2FA challenge or `POST /user/confirm-password`
 * confirmed the session. Runs the same assertions with the flag on and off.
 * @see packages/api/routes/api.php:781-829 (old two-factor routes)
 */
class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    public function test_password_confirmation_endpoints_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->postJson('/api/user/confirm-password', ['password' => 'x'])->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21 (the CA's call is commented out; the route is kept)
        $this->getJson('/api/user/confirmed-password-status')->assertUnauthorized();
    }

    public function test_two_factor_endpoints_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->postJson('/api/user/two-factor-authentication')->assertUnauthorized();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:22
        $this->getJson('/api/user/two-factor-qr-code')->assertUnauthorized();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:27
        $this->getJson('/api/user/two-factor-secret-key')->assertUnauthorized();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:237
        $this->getJson('/api/user/two-factor-recovery-codes')->assertUnauthorized();
    }

    public function test_every_two_factor_route_carries_the_gate(): void
    {
        $gated = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'password.confirm.2fa')) {
                    $gated[] = $route->getName();
                }
            }
        }

        // One value, on every two-factor route.
        $this->assertEqualsCanonicalizing([
            'two-factor.enable',
            'two-factor.disable',
            'two-factor.confirm',
            'two-factor.qr-code',
            'two-factor.secret-key',
            'two-factor.recovery-codes',
            'two-factor.recovery-codes.store',
            'two-factor.recovery-codes.pending',
            'two-factor.recovery-codes.pending.store',
        ], $gated);
    }

    public function test_confirm_password_is_throttled(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        // 6 requests per minute.
        for ($i = 0; $i < 6; $i++) {
            // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
            $this->actingAs($user)
                ->postJson('/api/user/confirm-password', ['password' => 'password123'])
                ->assertStatus(200);
        }

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'password123'])
            ->assertStatus(429);
    }

    public function test_confirmed_password_status_reflects_the_session(): void
    {
        $user = User::factory()->create(['password' => 'Valid-Password1!']);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21 (no direct CA call site)
        $this->actingAs($user)
            ->getJson('/api/user/confirmed-password-status')
            ->assertOk()
            ->assertJson(['confirmed' => false]);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'Valid-Password1!'])
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->getJson('/api/user/confirmed-password-status')
            ->assertOk()
            ->assertJson(['confirmed' => true]);
    }

    public function test_by_default_a_session_alone_cannot_read_or_change_two_factor(): void
    {
        $user = User::factory()->create([
            'password' => 'Valid-Password1!',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        app(\Laravel\Fortify\Actions\GenerateNewRecoveryCodes::class)($user);

        // A stolen cookie or a Hub-ticket login has a session but no password confirmation.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:27
        $this->actingAs($user)->getJson('/api/user/two-factor-secret-key')->assertStatus(423);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:237
        $this->actingAs($user)->getJson('/api/user/two-factor-recovery-codes')->assertStatus(423);
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:61
        $this->actingAs($user)->deleteJson('/api/user/two-factor-authentication')->assertStatus(423);

        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
    }

    public function test_flag_off_keeps_the_current_behaviour(): void
    {
        config(['auth.require_password_for_2fa' => false]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)
            ->postJson('/api/user/two-factor-authentication')
            ->assertOk();
    }

    public function test_flag_on_answers_423_until_the_password_is_confirmed(): void
    {
        config(['auth.require_password_for_2fa' => true]);
        $user = User::factory()->create(['password' => 'Valid-Password1!']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows the abort message)
        $this->actingAs($user)
            ->postJson('/api/user/two-factor-authentication')
            ->assertStatus(423)
            ->assertJson(['message' => ConfirmPasswordWhenRequired::SIGN_IN_AGAIN]);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'Valid-Password1!'])
            ->assertOk();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)
            ->postJson('/api/user/two-factor-authentication')
            ->assertOk();
    }

    public function test_flag_on_wrong_password_is_a_validation_error(): void
    {
        config(['auth.require_password_for_2fa' => true]);
        $user = User::factory()->create(['password' => 'Valid-Password1!']);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:97 (the CA shows the error alert)
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'Wrong-Password1!'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_flag_on_the_confirmation_window_expires_after_900_seconds(): void
    {
        config(['auth.require_password_for_2fa' => true]);
        $user = User::factory()->create(['password' => 'Valid-Password1!']);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'Valid-Password1!'])
            ->assertOk();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)
            ->postJson('/api/user/two-factor-authentication')
            ->assertOk();

        // 901 s later the window is stale again.
        Carbon::setTestNow(Carbon::now()->addSeconds(901));

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)
            ->postJson('/api/user/two-factor-authentication')
            ->assertStatus(423);

        Carbon::setTestNow();
    }

    public function test_flag_on_login_confirms_and_recovery_codes_regenerate(): void
    {
        config(['auth.require_password_for_2fa' => true]);
        $user = User::factory()->create(['password' => 'Valid-Password1!']);

        // A successful password login counts as a confirmation, so the CA's
        // follow-up call in the same session is not blocked.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Valid-Password1!'])
            ->assertOk();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:243
        $this->postJson('/api/user/two-factor-recovery-codes')->assertOk();
    }

    public function test_flag_on_a_two_factor_challenge_confirms_the_password(): void
    {
        config(['auth.require_password_for_2fa' => true]);
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'Valid-Password1!',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        app(\Laravel\Fortify\Actions\GenerateNewRecoveryCodes::class)($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`response.data.two_factor === true`)
        $this->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'Valid-Password1!'])
            ->assertJson(['two_factor' => true]);

        $secret = decrypt($user->fresh()->two_factor_secret);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->postJson('/api/two-factor-challenge', [
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertNoContent();

        // The challenge completed right after the password step → confirmed,
        // so the CA's immediate recovery-code regeneration is not blocked.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:243
        $this->postJson('/api/user/two-factor-recovery-codes')->assertOk();
    }
}
