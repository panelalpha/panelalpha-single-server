<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A password reset recovers an account someone else may be in: a sign-in
 * waiting for the two-factor code and the API keys end with it.
 */
final class PasswordResetEndsAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    public function test_a_reset_ends_a_sign_in_waiting_for_the_two_factor_code(): void
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`two_factor`)
        $this->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'Old-Password1!'])->assertExactJson(['two_factor' => true]);

        $this->resetPassword($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->postJson('/api/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:608 (the error message)
            ->assertJsonValidationErrors('code');
        $this->assertGuest();
    }

    public function test_a_reset_revokes_the_api_keys_and_confirms_the_address(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'email_verified_at' => null]);
        $this->key($user);

        $this->resetPassword($user);

        $this->assertTrue($this->keyRevoked($user));
        $this->assertNotNull($user->fresh()?->email_verified_at);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_password_change_revokes_the_api_keys_only_when_it_was_required(bool $required): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!', 'password_change_required' => $required]);
        $this->key($user);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)->putJson('/api/user/password', [
            'current_password' => 'Old-Password1!', 'password' => 'New-Password1!', 'password_confirmation' => 'New-Password1!',
        ])->assertOk();

        $this->assertSame($required, $this->keyRevoked($user));
    }

    public function test_a_changed_address_is_no_longer_confirmed(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!', 'email_verified_at' => now()]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)->putJson('/api/user/edit/email', ['email' => 'user@example.com', 'password' => 'Old-Password1!'])->assertOk();
        $this->assertNotNull($user->fresh()?->email_verified_at);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)->putJson('/api/user/edit/email', ['email' => 'new@example.com', 'password' => 'Old-Password1!'])->assertOk();
        $this->assertNull($user->fresh()?->email_verified_at);
    }

    private function resetPassword(User $user): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:290
        $this->postJson('/api/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();
    }

    private function key(User $user): void
    {
        app(UserApiTokens::class)->create($user, UserApiKind::REST, 'CI', null, null);
    }

    private function keyRevoked(User $user): bool
    {
        return app(UserApiTokens::class)->of($user, null)[0]['revoked_at'] !== null;
    }
}
