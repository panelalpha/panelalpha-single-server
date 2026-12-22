<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `POST /user/two-factor-authentication {"force": true}` on a confirmed 2FA
 * keeps the secret and the recovery codes the user has; it replaces only a
 * secret that is not confirmed yet.
 */
class TwoFactorForceEnableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function userWithTwoFactor(bool $confirmed): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt((string) json_encode(['recovery-one', 'recovery-two'])),
            'two_factor_confirmed_at' => $confirmed ? now() : null,
        ])->save();

        return $user;
    }

    /**
     * @return array{mixed, mixed}
     */
    private function secrets(User $user): array
    {
        $fresh = $user->fresh() ?? $user;

        return [decrypt((string) $fresh->two_factor_secret), decrypt((string) $fresh->two_factor_recovery_codes)];
    }

    public function test_force_keeps_a_confirmed_secret_and_its_recovery_codes(): void
    {
        $user = $this->userWithTwoFactor(true);
        $before = $this->secrets($user);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18 (with `force`, as an API client sends it)
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication', ['force' => true])->assertOk();

        $this->assertSame($before, $this->secrets($user));
        $this->assertNotNull($user->fresh()?->two_factor_confirmed_at);
    }

    public function test_force_still_replaces_a_secret_that_is_not_confirmed(): void
    {
        $user = $this->userWithTwoFactor(false);
        $before = $this->secrets($user);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18 (with `force`, as an API client sends it)
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication', ['force' => true])->assertOk();

        $after = $this->secrets($user);
        $this->assertNotSame($before[0], $after[0]);
        $this->assertNotSame($before[1], $after[1]);
    }
}
